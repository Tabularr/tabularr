---
title: Metadata choices
description: Choose, for one title or for many at once, which source its details come from first, the episode order, the language the metadata providers answer in, the country whose certification counts, and whether it has its original title.
order: 6
where:
  - Media Table
covers:
  - src/Web/Controllers/MetadataChoicesController.php
  - src/Web/Services/MetadataChoiceEditor.php
  - src/Web/Services/MetadataChoiceFields.php
  - src/Web/Services/MetadataChoiceOrders.php
  - src/Web/Services/MetadataChoicePlans.php
  - src/Web/Services/MetadataChoicePreview.php
  - src/Web/Services/MetadataChoiceRequests.php
  - src/Web/Services/MetadataChoicePanels.php
  - src/Web/Presenters/MetadataChoicesPanel.php
  - src/Web/Views/partials/ctx-dialog-metadata-choices.php
  - src/Web/Views/partials/metadata-choices-changes.php
  - web/assets/js/app/metadata-choices.js
help:
  - dialog:metadata-choices
---

*Metadata Priority* on {page:Settings.Metadata} decides which source each detail comes from first, for the whole library. *Metadata Choices* overrides that for one title, or for the titles you select. So you can take an anime's episode titles from TMDB, or show a movie in Spanish, without changing anything else.

<!-- fold What is a source? -->
A source is an app or a site that knows something about a title: Sonarr, Radarr, or Lidarr, a media server such as Plex, or a metadata provider such as TMDB. Each may have a different name, a different date, or none. Tabularr shows one value for each detail, from the first source that has one.
<!-- /fold -->

## Open it

- For one title, choose *Title Metadata Choices* under *Edit* in the title commands, the three dots on the panel's band, or right-click one of its rows and choose it under *Edit*. A file or a season folder opens the choices of the whole title it belongs to, because the choices are kept for the title and not for one episode or one season.
- For several titles, select files or title folders from each, right-click the selection, and choose *Title Metadata Choices* under *Edit*. One dialog takes up to 1,000 titles.

## The choices

| Field | What it does |
|---|---|
| *First Source* | The source that comes first for the title, its seasons, and its episodes. The others fill in what it leaves empty. The IDs never follow it, so this choice can't change which title it is. The list names the sources in the order of *Metadata Priority*, and *Use Default* takes the first of them, or the library path's own first source when the path has one |
| *Episode Order* | The order a series' episodes are numbered in. For one series, whether or not a media server has it, the dialog shows the order Tabularr numbers it by, such as `TVDB Aired (matches Sonarr)`, beside *Open in Episode Matching*, which opens the series' card under *Episode Matching* in {page:ReviewMatches}, where you change its order. For a selection you choose *Aired*, *DVD*, or *Absolute* for all its series at once, and choosing an order makes its provider the first source, which you can set back afterwards |
| *Language* | The language TMDB and TVDB use for the title. The title, summary, tagline, genres, and the names of its seasons and episodes then come from a provider first |
| *Certification Country* | The country whose age rating the providers give. Where a provider has none for that country, the next source's rating shows |
| *Use Original Title* | *Yes* gives the title the name it was released under, such as `Le Fabuleux Destin d'Amélie Poulain` for `Amélie`, from the first source that has one. *No* gives it its usual name |

*Use Default* uses the title's library path, and then the settings, and the line under each field shows the resulting value in bold, so you can see it at a glance. The line says where the value comes from when it isn't {page:Settings.Metadata}, such as the library path or *Metadata Priority*, and the bottom of the dialog says once that the other defaults are set there. A path's own choices are in its dialog, as [Metadata of a path](../settings/libraries.md#metadata-of-a-path) explains. An album only has *First Source*, because the providers have no music.

A source is listed once its connection is on, and *NFO Files* once a [library path reads them](../settings/libraries.md#nfo-files). TMDB, TVDB, and NFO files only cover movies and series, and MediaInfo, which reads the files' own tags, only covers music.

## What Changes

As you change a field, the bottom of the dialog says what saving would change:

- the new title
- how many episode titles would come from another source
- how many requests the save sends to the providers

A title in another language isn't stored, so for one title the dialog asks the provider for it, and asks the next provider if the first has no translation. An original title is stored, so it needs no request. For a selection, it says the titles will be known after the save.

![Metadata Choices for 1883 with Plex as its first source](shot:metadata-choices "Plex chosen as the first source, and What Changes at the bottom of the dialog."){.narrow}

For a selection, every field starts at *No Change*, and only the fields you change are saved. The line under a field counts what the titles have now, and how many a change would affect.

When you choose an order for a selection, a series whose providers don't have that order keeps its own. *Show Series* lists the series with files the order doesn't include.

*Use Default for All* resets every field. *Save* is only available once something has changed.

## After the save

Titles change at once where the sources already have the values. A provider that has to be asked again in another language, country, or episode order is asked in the background by {task:2522e26c} or {task:92a9f0b3}, and the titles update again when it answers.

> [!NOTE]
> {task:ee3206ea}, {task:edf12298}, and every other task that names files from a template use the new title from their next run, so a template that holds the title renames the file to the title in another language, or to its original title, the next time one of them runs. {task:79c42c09} names the folder as Sonarr or Radarr does, so a choice here does not change it.

The panel's *Sources* tab marks the first source and says which details it left empty. The *Overview* only mentions it when the first source has nothing at all for the title, and lists what was chosen among the title's details. *First Source* and *Metadata Choices* are also table columns and filters.

## Pitfalls

- If no source has an original title for a title, *Use Original Title* keeps the usual one, and the dialog says so.
- A first source that has no match for a title changes nothing until it gets one. *Find a Match* on the *Overview* takes you to the title's matches.
- A title that neither TMDB nor TVDB has in the language keeps the name Sonarr, Radarr, or your media server gives it, and so does an episode or a season they only number, such as `Folge 3`. If no other source names it either, it shows its original name.
- A language also asks for that provider's images in the language, so a poster from TMDB or TVDB may change too.
- Choosing an episode order for a selection replaces an order chosen for a series' other provider, here or with *Set in Tabularr* under *Episode Matching* in {page:ReviewMatches}. Clearing the order leaves the first source as it is.
- A series that no view of *Episode Matching* lists yet, because Tabularr has not compared its files with the episode orders of TMDB and TVDB, shows that sentence in place of *Open in Episode Matching*.
- A choice survives scans, updates, and deleting a connection. Only purging the title removes it.
