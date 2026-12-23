---
title: Add Titles Back to Media Manager
description: Add Titles Back to Media Manager adds the titles of the chosen files back to the Sonarr, Radarr, or Lidarr that last held them, with the same root folder, quality profile, and monitoring, and searches for nothing unless you ask.
order: 4
covers:
  - task:3fc27da9
  - src/Tasks/User/Manage/AddToMediaManager.php
  - src/Connections/Servarr/Services/ServarrTitleAdder.php
  - src/MediaManager/MediaManagerTitleAdder.php
help:
  - task:3fc27da9
---

## When to use it

Use it after Sonarr, Radarr, or Lidarr lost titles you still want, such as after:

- a database that had to be rebuilt
- a title removed by mistake
- a drive that failed and took the files with it

Tabularr remembers the quality profile, the monitoring, and the series type of every title those apps held, so it can add them back the way they were. It remembers them after a sync has noticed that the title is gone, when the rest of Tabularr already shows the title as one that no media manager holds.

## What it does

A title removed from Sonarr, Radarr, or Lidarr is gone from its wanted list, so nothing downloads it again. Adding thousands back by hand means finding each one, choosing its root folder and quality profile, and remembering whether it was monitored.

The task does that for every title among the chosen files. It follows on from [List Library File History](/manual/find-tasks/list-library-file-history): select the removed rows in its results, and choose *Add Titles Back to Media Manager* above the table. That also works for the files of a library you removed from Tabularr, which *List Library File History* lists with *Include Removed Libraries* checked.

| Kind | Added to | By | Monitoring |
|---|---|---|---|
| Series | Sonarr | TVDB ID | Every season when the series was monitored, none when it was not |
| Movie | Radarr | TMDB ID | The movie when it was monitored, with the minimum availability Released |
| Album | Lidarr, as its artist | MusicBrainz artist ID | The chosen albums that were monitored, and no others. The artist is monitored when one of them is |

<!-- fold What is a root folder? -->
Sonarr, Radarr, and Lidarr keep each title in its own folder inside a root folder you set up under Settings → Media Management, such as `/tv` or `/movies`. Every title needs one, and its folder inside it is named after the title.
<!-- /fold -->

## How it works

<!-- task:summary 3fc27da9 -->

1. It reads each chosen file's title from Tabularr's records, so even a file that is no longer on disk still names its title.
2. It finds the Sonarr, Radarr, or Lidarr that last held each title, and the quality profile and monitoring it had there. With *Skip Unmonitored Titles* or *Skip Titles Without Files* on, a title the option leaves out is skipped here, before anything is asked.
3. The root folder is the folder the title's folder sat in, translated through the connection's path mappings. It has to be one of that app's root folders, and the title's folder keeps its name.
4. It looks the title up in that app by its ID. A title it already holds is skipped.
5. It adds the title. With *Search for Added Titles* off, the media manager does not search, and waits for new releases instead.

Each title is added once, on its first file, and the task monitor shows the same outcome on its other files.

To see what a run would add before it adds anything, switch the *Run Task* dialog from *Live* to *Dry Run*, in its footer left of *Cancel*. The dry run looks each title up in Sonarr, Radarr, or Lidarr and lists each one it would add, with the root folder, such as "Sonarr would add Show under /tv", and adds none.

### Undo

Delete the title in Sonarr, Radarr, or Lidarr. The task changes no file, so there is nothing else to undo.

## What it needs

<!-- task:needs 3fc27da9 -->

It needs the connection that held the title, still set up in Tabularr and turned on, with the same root folder and a quality profile of the same name. A title is skipped when Tabularr does not know the quality profile it had, because no Sonarr, Radarr, or Lidarr ever held it, or because it was removed there before you updated to a version that remembers removed titles. Add such a title in Sonarr, Radarr, or Lidarr by hand.

## Options

<!-- task:options 3fc27da9 -->

### Search for Added Titles

*Search for Added Titles* starts off on purpose. Adding thousands of titles with a search each would send thousands of searches to your indexers at once, and most indexers limit how many they answer in a day. While it is off, the titles wait in the wanted list, and Sonarr, Radarr, or Lidarr grabs a new release when one appears. Search for a few titles by hand there when you want them sooner.

### Skip Unmonitored Titles

A title the media manager held unmonitored is skipped, so only the titles it monitored when it last held them come back, and the shows you had stopped following stay out. For music, an artist comes back when Lidarr monitored at least one of the chosen albums. The option starts off, so every title comes back.

### Skip Titles Without Files

A title whose files were all removed from the library is skipped, so only the titles with at least one file still in the library come back, and the titles whose files you deleted on purpose stay out. The option starts off, so the titles of removed files come back too.

## What it skips

<!-- task:skips 3fc27da9 -->

## What overrides it

<!-- task:overrides 3fc27da9 -->

## Pitfalls and quirks

### A series whose type Tabularr never read
<!-- earlier name: A series comes back as anime only by its genre -->

Sonarr numbers and names the episodes of daily and anime series their own way, so a series comes back with the type Sonarr gave it: Standard, Daily, or Anime. A series that left Sonarr before Tabularr read its type comes back as Anime when its genres include Anime, and as Standard otherwise. Check the series type in Sonarr after adding such a series.

### An artist Lidarr holds already is skipped

Lidarr adds whole artists, so an album whose artist Lidarr still has is skipped with "Lidarr holds this artist already", even when the album itself is gone. Monitor the album in Lidarr instead.

### An album the metadata profile leaves out stays out

Lidarr gives the artist its root folder's metadata profile, and lists only the albums that profile allows. Its Standard profile allows only studio albums, so a soundtrack or a live album does not come back and stays unmonitored. Allow that album type in the profile, under Settings → Profiles in Lidarr, and monitor the album there.

### Minimum availability is Released

Tabularr keeps no record of a movie's minimum availability, so every movie comes back with Released, which is also what Radarr's own *Add* dialog starts with. Change it in Radarr for a movie you want grabbed sooner.

### Tags do not come back

The title comes back with its root folder, quality profile, and monitoring, but without its tags. Add them again in Sonarr, Radarr, or Lidarr.

### A renamed quality profile

The profile is matched by name. A title whose profile was renamed or deleted since fails, naming the profile it looked for, and the other titles carry on.

## Examples

A Sonarr database rebuilt from an old backup lost three series. Run [List Library File History](/manual/find-tasks/list-library-file-history) with *Files to List* set to *Removed Files*, select their rows, and choose *Add Titles Back to Media Manager*.

| Title | Result | Media Manager |
|---|---|---|
| Severance (2022) | Sonarr Main added Severance under /tv | Sonarr Main |
| The Office (US) (2005) | Skipped: Sonarr Main holds this title already | Sonarr Main |
| Shōgun (2024) | Failed: Sonarr Main has no quality profile named HD-1080p | Sonarr Main |

A movie whose folder sat in a folder that is not one of Radarr's root folders fails, naming the folder it looked for, such as `/movies/Chinese`. Add that root folder in Radarr and run the task again on the failed rows.
