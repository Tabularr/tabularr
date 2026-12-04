---
title: How the scan tasks work
description: The eleven scan tasks share one runner. They differ in whether they walk the disk and in how much they ask MediaInfo, the media managers, and the media servers.
order: 1
covers:
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Tasks/System/LibraryScanSummary.php
  - src/Library/ValueObjects/ScanGates.php
  - src/Library/Scanner/LibraryScanner.php
  - src/Scheduling/ScanScheduleSkips.php
---

Twelve tasks share one scanner, and each task's own page covers only what that task does differently. [Scan and update](/guides/your-library/scan-and-update) says which one to use and where the buttons are. This page covers what they have in common.

## What each one reads

| Task | Walks the disk | MediaInfo | Media managers | Media servers | TMDB and TVDB |
|---|---|---|---|---|---|
| {task:bb3ab062} | Yes | Files with none | Titles this run changed | Titles this run changed | Titles this run found or changed, and titles an earlier run found no answer for, searched by name when no app names an ID |
| {task:df67aee3} | Yes | Files with none | Every title in scope | Every library in scope, by what changed on Jellyfin and Emby | Titles in scope with no data, a failed fetch, or a new ID |
| {task:46b98506} | Yes | Files with none | Every title in scope | Every library in scope, read in full | Titles in scope with no data, a failed fetch, or a new ID |
| {task:0f412423} | Yes | Files with none | None | None | None |
| {task:0a44d5f0} | No | None | Every title in scope | None | None |
| {task:035ebe58} | No | None | None | Plex, in full | None |
| {task:73a56416} | No | None | None | Jellyfin, in full | None |
| {task:b299c95a} | No | None | None | Emby, in full | None |
| {task:2522e26c} | No | None | None | None | Every title in scope, from TMDB |
| {task:92a9f0b3} | No | None | None | None | Every title in scope, from TVDB |
| {task:dd26fdf5} | No | None | None | None | Titles TMDB or TVDB changed since the last refresh, and a daily slice of the oldest |
| {task:7c1de84a} | For NFO files alone | None | None | None | None |

A run over some folders asks only the apps that serve them. A media manager takes part when a folder's library path is assigned to it. A media server takes part when the folder's library path names it, and a folder whose library path names no media server includes all of them. The task log names each app left out, and why. {task:df67aee3} and {task:0a44d5f0} also warn when no library path in the run is assigned to a media manager. {task:8f33f57a} reads what a media manager still owes, {task:aaae34bd} what a media server still owes, and the next scan that asks that app reads the rest.

While {setting:scan.read_mediainfo} on {page:Settings.Scanning} is off, the four tasks that read MediaInfo for files with none read no MediaInfo at all, and the files wait for {task:a3596770}. Everything else in the table stays as it is.

{task:df67aee3} and {task:46b98506} also fill missing absolute episode numbers, as {task:0f412423} does. {task:3dd385ff} is not one of the twelve. It reads MediaInfo again without going through the folders, so it has a page of its own.

*Search Missing* on a *Missing* view of [Metadata Matches](/manual/media-table/metadata-matches) starts {task:2522e26c} or {task:92a9f0b3} over every library for only what {task:df67aee3} reads from that provider: titles with no data, a failed fetch, or a new ID, and titles to search by name.

## What a walk does

A walk compares every file on disk with the library. A file whose size and modified time are unchanged costs almost nothing, which is why a repeat scan is quick. A new file is added, a renamed or moved file keeps its history, and a file that is gone is marked missing, with its title and history kept.

A scan of a library path whose *Read NFO Files* is on also reads the [NFO files](/manual/settings/libraries#nfo-files) that are new and the ones that changed.

A scan changes no media file. It writes only to Tabularr's database, so it still works while {setting:library_read_only} is on, and there is nothing to undo.

## What stops a scan from doing damage

- A library path that cannot be opened is skipped, and every file indexed under it stays as it is.
- A scan that would mark more than {setting:library.bulk_delete_guard_percent} of the library missing stops before it marks anything. A scan you start is judged only by the files it finds missing. A scan started by a schedule, the folder monitor, the *Media Table*'s check of files on disk, a connection, or an API call also counts the files such scans marked missing in the last 24 hours that are still missing, when its own missing files and theirs add up to more than 25. The closing line gives both numbers, and {page:Settings.Status} shows the stop until a scan reads those folders without stopping. The first such scan adds a warning to {page:Settings.Events}, and later ones say so in their own closing line.
- If those files really are gone, start a scan of your libraries yourself. It marks the files it finds missing, and the earlier ones stop counting against automatic scans.
- When a share does not answer, the scan waits and says so, rather than taking the silence to mean the files are gone. After 2 minutes of silence in total, the scan carries on without the silent shares, and the files indexed there stay as they are.
- A share that stops answering partway through the scan keeps its files and gets one warning in the log. The scan reads no media info there, and the next scan that reaches the share reads it.
- A share that stops answering after the scan has started to read its folders holds the scan until it answers again, because the computer's own system waits for it. The {page:Tasks} then says "Waiting for" and the library path the scan is in, and once the share answers, the closing line says which path did not answer and for how long.
- A share that stops answering while the scan reads media info gets the same 2-minute wait. After that the scan leaves its remaining files unread, writes one warning naming the share, and the next scan that reaches it reads them.
- On Linux, an empty folder where a drive or share should be mounted keeps its files in the library: when /etc/fstab or a systemd mount unit mounts something there, when an earlier scan saw something mounted there, or when its systemd automount cannot mount its share. This holds even when the folder is inside a library path that is there. The closing line says which case applied. A folder that still holds most of its indexed files is scanned as usual, such as when the /etc/fstab line is out of date, and so is a folder an earlier scan saw mounted that holds its files again. A library path that is itself a mount point is learned the same way as a folder inside one. While nothing is mounted on such a folder, the scan does not open it, so a file another program writes into the empty folder is not added to the library.
- To retire a share an earlier scan saw mounted and that is gone for good, delete its folder. The closing line says so, and the next scan marks its files missing.
- Once a systemd automount has failed to mount its share, the scan stops asking it, so systemd keeps trying to mount it once its server is back.
- A folder named in the run that is gone while its library path is there has its files marked missing, and the closing line names the folder.
- A run over folders inside a library that finds none of them completes with a sentence naming each folder and why, and raises no failed-task alert. A run over a whole library, or over a library's own path, that can open none of its paths fails.

## Which runs overlap

Scans wait in the queue behind each other. A scheduled scan is skipped instead while a scan of all its folders, at the same level or deeper, is running or waiting, because that scan already reads what it would read. A scan of fewer folders does not stop it from running afterwards. Every scheduled scan is skipped while a library's first scan is under way. A scheduled scan also leaves out a library whose first scan has not started, which [Library Scan](library-scan.md#a-library-waits-for-its-first-scan-to-start) describes. {task:bb3ab062}, {task:df67aee3}, and {task:46b98506} are the three levels, in that order. The schedule of {task:df67aee3} is also skipped when {task:46b98506} is about to run, because the deep run covers its work. A schedule on an automatic interval follows the same rules, so a scan of one folder does not stop it. A skipped run waits for the next scheduled time. {task:a5f0a296} never runs at the same time as {task:bb3ab062}, {task:df67aee3}, or {task:46b98506}.

## What the task monitor shows

A scan lists its steps in the task monitor before it starts, and checks each one off as it ends. A
scan that walks the disk has three steps after the walk, and one more when a library path reads its NFO files.

| Step | What it does |
|---|---|
| Matching companion files | Moves a subtitle or other companion file onto the episode or track it names, for each title the walk changed |
| Reading NFO files | Reads the NFO files that are new or changed, or all of them in {task:7c1de84a} |
| Checking unlisted files | Asks Sonarr and Radarr to rescan a title whose changed file they did not list |
| Merging metadata | Applies the metadata priority order again to the titles the run changed |

A media server's step names the library it is reading and counts that library's items, as in
`Music: 30,500 of 59,200 tracks`. With two connections to one server, such as two Plex
servers, it names the connection too, as in `Music on Plex Music`. A step read in several
passes names its pass, as in `pass 2 of 3: music`, and counts that pass on its own. A step
whose first pass is done says `waiting for media info`, then `waiting for its turn` once media
info is done, until its next pass starts. After media info, Lidarr and each media server with
music to read make their later passes side by side, each in a process of its own, and the other
steps make theirs in turn. TMDB and TVDB start with the
media managers and media servers and look titles up beside them, so their steps count titles
with `fetching beside the other lanes` while media info still reads. A title waits until every
media manager and media server that covers it has answered, and a title found by name waits for
the end. A provider whose titles all wait for those answers ends its process, so it holds no memory
while it waits, and its step keeps its count and says `This lane waits for the media managers and the
media servers to answer.` The scan starts it again as soon as a source
answers. Each provider's step then finishes what the others answered last. A finished step names only the
passes that found work. One that counted in several passes names each with its count, as in
`35,733 titles found by the file scan, then 8 titles not yet answered`, and a finished media server step shows the titles and files it
matched where the other steps show their count, as in `203 titles, 4,946 files`. A step whose count has not moved for 20 seconds says
it is still working and for how long, and a server that takes 10 seconds or more for a page
says so, as in `Emby answers slowly, 31 s per page`.

A scan's progress bar follows time rather than the number of steps. Once the scan has listed
the files, it counts what it found: how many files are new, which of them are music and which
are video, and how many new titles they belong to. It then estimates every step from what
that work cost on a large first scan. Media info reads a video file about three times slower
than an audio file. A metadata provider looks up every new movie and series beside media info,
so on a first scan of a large library its lookups end long before media info does. Its step
then searches by name for the titles no source named, which waits for every source and adds a
few minutes at the end. While a step runs, the bar counts the time the
step has taken plus what its estimate says is left. A step slower than its estimate slows the
bar rather than stopping it, and the bar never moves backward. A step that finishes early
while media info is still reading moves the bar no further than media info does. Once media info
has read for a little while, files that read slower than estimated, as they do from a slow
network share, set how long the rest takes, whether media info runs alone or beside the
connections. A walk that lists the folders much slower than estimated says the files sit on a slow
share before media info starts, so the bar counts on slower reads from the start, and on reads
as slow as a full read even when the scan reads the files fast, because a fast read over a slow
share waits on the network just as long.

*Scan & Update* and *Deep Scan & Update* follow time the same way. Their media managers and media
servers read every title and file in the folders, not only the new ones, so the scan first
counts the titles your library already holds and estimates those reads from them: about a
tenth of a second a series for Sonarr, less for a movie, and a few milliseconds a file for a
media server. After a purge, when every file is new again, the bar moves through the long walk
and media info rather than waiting near the start. In *Deep Scan & Update* a metadata provider looks up
every title in the folders, so the bar sizes it by every title. In *Scan & Update* it looks up only what is
due, and the scan counts those titles before it starts: titles never looked up, a lookup that
failed, and titles asked in another language or country. After an update that makes every
title due, the bar sizes the providers by every title. What the count cannot see, such as an
ID that changed, is sized by the provider's own pace once a tenth of its titles is done. *Re-read MediaInfo* and the force tasks that do not go through
the folders fill their bar step by step.

## What the closing line counts

"Checked" counts the files the run saw, and "changed" the files it added, renamed, moved, relinked, changed, or marked missing. A run that does not go through the folders counts the titles it refreshed instead, and says so when no connection is turned on, when one has no API key, or when none covers the folders it ran on.

*Deep Scan & Update* says how many files it found on disk and how many changed, and then for each source how many titles or files it checked and how many it corrected, such as "1,200 files checked on disk, none changed; 48 files checked against NFO files, 1 corrected; 120 titles checked against Sonarr, none corrected." A source that corrected nothing says "none corrected", so a library that was already up to date is seen to come back clean. It checks everything Tabularr holds against every source except MediaInfo and writes only what is out of date or wrong, which makes it the scan to run when anything still looks out of date after *Scan & Update*.
