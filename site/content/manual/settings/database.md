---
title: Database
description: Database shows where the library database lives and how large it is, sets how much memory it may use, and clears out records that no library holds anymore.
order: 21
where:
  - Settings → Database
covers:
  - page:Settings.Database
  - src/Web/Views/pages/settings/database.php
  - src/Web/Views/partials/settings/database
  - web/assets/js/app/settings-database.js
  - src/Library/Cleanup/LibraryDataPurger.php
  - src/Tasks/System/DatabaseOptimizeSystemTask.php
  - setting:library_cache_size_mb
  - task:a5f0a296
help:
  - page:Settings.Database
---

Come here after you remove a library or change its paths and its old records are still around, or when you want the disk space from a large purge back right away. Database backups are on {page:Settings.Backups}.

## Storage

*Database Folder* shows the folder the database files are in. You can't change it here, because it is set as `db_dir` in `config.json` and needs a restart. If it is blank there, Tabularr uses `databases` in the data folder.

The table below it lists the library database and the runtime database, which holds task logs and events, each with its write-ahead log and the space an optimize would free up. *File History* says in one sentence how many earlier versions of your files the library database keeps, about how much space they take, and what share of all the files it lists they are. *MediaInfo History* below it says:

- how many replaced files have their MediaInfo kept
- about how much space that takes
- when the oldest was kept

It links to the setting on {page:Settings.Tasks} that decides how long it is kept.

## Performance

| Setting | What it does |
|---|---|
| {setting:library_cache_size_mb} | How much memory each of Tabularr's processes can use to keep database pages ready, from 8 to 4,096 MB. *Automatic* uses 16 MB on every computer, because a larger cache did not make the folder view any faster on a large library. The background runner, which never shows the folder view, uses at most 8 MB whatever this says. A change takes effect after Tabularr restarts. Advanced. |

## Maintenance

| Row | What it does |
|---|---|
| *Optimize Databases* | Runs {task:a5f0a296}, which checks every database file for damage, removes stale rows, and rebuilds each database file so the space it no longer needs goes back to the disk. Nothing else can write to a file while it is being rebuilt, which takes minutes on a large library. If it finds damage, it stops before changing anything, and {page:Settings.Status} shows the damage until you restore from {page:Settings.Backups}. Its schedule on {page:Settings.SystemSchedules} also runs it, every Monday at 00:30 unless you change that, and on the first night after an upgrade that leaves a lot of free space. A scheduled run rebuilds a file only when a tenth of it or more is free space. A backup due while it runs waits for it to finish. |
| *Purge Orphaned Files* | Removes the records of files whose path isn't in any library, with their MediaInfo, release details, history, and what your apps reported about them. Their titles stay. Every title with no folder of its own is removed too, with all its file records and its tags. It runs in the background as {task:b4631100}, and its dialog shows how far it is. |
| *Remove Empty Titles* | Removes titles that have no files left, because every file under them was matched at another path, or because a *Library Scan* placed each of their files in another title, as it does when you change a path from *Other* to *Movie* or *Series*. Their seasons, episodes, tags, and credits are removed with them, as are your choices for them and what your apps reported. The files stay in the library under the title that has them now. A title whose files moved and that holds tags you added or choices you made, such as a provider match, a metadata choice, a kept folder name, or a rule's tag you removed by hand, is listed by name in the dialog and kept unless you check it there. A title that never had its files moved and holds such tags or choices is not removed, and neither is a title merged into another, because *Split Apart* in its [Title History](../tasks/title-history.md) needs it. It runs in the background as {task:b4631100}, and its dialog shows how far it is. |
| *Remove Albums Without Audio or Video* | Lists the albums whose files never held a track, such as a folder of covers Lidarr saved for an album you haven't downloaded, each with its folder and the files it has, and removes the ones you leave checked, however many thousands that is. Their tracks, tags, and credits are removed with them, as *Purge Scanned Data* removes them. The files stay on disk and in the library, and the next scan lists them without an album. It runs in the background as {task:b4631100}, and its dialog shows how far it is. |

The first two removals count what they would remove, such as "436 of 138,000 indexed files", and *Remove Albums Without Audio or Video* lists each album. Each only goes ahead once you check that you understand and confirm. They only remove records and never touch a file on disk. A file that comes back under a library is found again by the next scan.

<!-- fold Why can an album hold only covers? -->
A music library makes an album of a folder that holds a track, and a folder that holds only a picture or a text file, such as `cover.jpg` or `artist.nfo`, makes none. A cover found before its album's first track waits without an album until the track arrives. An album made of covers alone, often one Lidarr is still waiting for, stays until you remove it here, because Tabularr never removes an album without asking. An album whose tracks went missing held music once, and it is not listed.
<!-- /fold -->

## Pitfalls

### Optimize does not run after a purge

A purge or a library removal never starts *Optimize Databases* by itself, because rebuilding a large file locks it while the rebuild runs. The space comes back at the next weekly run when it is a tenth of the file or more, or right away with *Optimize Databases*.
