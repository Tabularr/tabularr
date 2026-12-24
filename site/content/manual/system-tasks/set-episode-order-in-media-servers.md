---
title: Set Episode Order in Media Servers
description: Set Episode Order in Media Servers sets the order a series follows in Plex, Jellyfin, or Emby, shows what every episode becomes first, saves and restores what people watched, and can be taken back.
order: 34
covers:
  - task:79e7bc1a
  - src/Tasks/System/SetEpisodeOrderSystemTask.php
  - src/MediaServer/EpisodeOrders
  - src/Connections/Plex/EpisodeOrders
  - src/Connections/Jellyfin/EpisodeOrders
  - src/Web/Controllers/SetEpisodeOrderController.php
  - src/Web/Services/SetEpisodeOrderPreview.php
  - src/Web/Presenters/OrderPreview.php
  - src/Web/Views/partials/set-episode-order
  - src/Web/Views/partials/review-matches-order-changes.php
  - web/assets/js/app/set-episode-order.js
moved_from:
  - /manual/system-tasks/set-episode-order-in-plex
help:
  - task:79e7bc1a
  - dialog:set-episode-order
  - subject:episode-order-watch-history#why-do-i-need-to-save-watch-history
  - subject:episode-order-two-libraries#a-series-in-two-libraries
  - subject:episode-order-not-offered#plex-lists-only-some-of-tmdbs-orders
  - subject:episode-order-unread-accounts#accounts-that-cannot-be-put-back
buttons:
  - Undo…
---

## When to use it

Use it when Plex, Jellyfin, or Emby numbers a series' episodes in a different order than your files do, or to keep an ended series on TVDB's order when you change a library's default. [Episode orders](../media-table/episode-orders.md) explains what an order is and which of your series are affected.

## What it does

It sets the episode order of a series on one of your media servers, for one series or for hundreds at once. On a Plex server it is "Episode ordering" in a show's advanced settings, and on a Jellyfin or Emby server it is "Display order" in the series' metadata editor, as [Jellyfin and Emby](#jellyfin-and-emby) explains. No file on your disks changes. The dialog's title names the type of the server it sets, such as *Set Episode Order in Jellyfin*, and when more than one server holds the series, a menu at the top of the dialog chooses the server.

| Dialog | Where it opens | What it asks of each series |
|---|---|---|
| *Set Episode Order* | *Set Episode Order…* on {page:ReviewMatches}, on the *Wrong Order* half of *Episode: No Match*, and *Set in Plex…*, *Set in Jellyfin…*, or *Set in Emby…* in the panel of that server, for an order whose name you click on a series' card under *Episode Matching*. *Set Episode Order in Media Servers…* under *Edit* in the right-click menu of several series in the media table. One series has *Open in Episode Matching* there and in its ⋯ menu instead, which opens its card | The order you choose |
| *Pin to TVDB* | *Pin to TVDB…* under *Edit* in the right-click menu of several series | The TVDB order it follows through its library today, set on the series itself |
| *Undo Episode Order* | *Undo…* and *Undo All…* under *Episode: Set in Media Servers* | The order from before |

## How it works

<!-- task:summary 79e7bc1a -->

1. The dialog reads the series from Plex, with the orders Plex offers for it at that moment, under Plex's own names, and offers every one of them under *New Order*. Plex still offers TVDB's orders, under names such as `Deprecated - TheTVDB (Aired)`, or `TheTVDB (Aired)` for a series Plex shows in TMDB's order, but Plex has gotten no new data from TVDB since December 3, 2026. The dialog keeps the names Plex gives and says "Not updated" under *Order Now* when the series is in one of them, whichever name Plex uses. Choosing one for a series that has not ended adds a warning that new episodes and changes at TVDB do not reach Plex in that order, and in the list of several series, "Not updated" under *New Order* says the same when you point at it. Once Plex no longer lists an order, the dialog no longer offers it. While the dialog reads, it says so, and after a few seconds it adds that a series with many episodes takes longer to read. Tabularr keeps what it read, so the next time you open the dialog it shows the series at once, as [What the dialog keeps](#what-the-dialog-keeps) explains.
2. It asks Plex's metadata service which episode the chosen order puts at each file's number, and lists every file before and after. With several series the dialog shows twenty at a time and reads only the page you see, five series in each request, one request after another. A series whose read gets no answer, such as when the connection to Tabularr drops for a moment, says "Tabularr could not read this series." in its row, the reading goes on with the next series, and the dialog says at the end how many series it could not read. Such a series is still set to the order you choose, because the task reads it again when it runs.
3. With *Preserve Watch History for This Series* checked, the task saves what every account has watched of each series whose change can move watch marks, in a single save, and reads the accounts a few at a time. A series whose episodes all keep their season is not saved, and neither is a series *Pin to TVDB* sets in a single library, because a pin moves no episode.
4. It reads each series again, and when the run saves several, the watch history of each one it saved too, so a mark set since the start goes to the right episode. If the watch history cannot be read then, the series is left out. It sets the order and reads the series from Plex once right after, so a series takes a second or two. Plex shows each file as its metadata service lists the order, which the dialog showed before the change, so a file that the list gives another episode, or none, is counted in the run's result, named in the run's log, and no fault of the run. The run's log has a line for each series, which names every such file. The result names the page each series is listed on now under *Episode Matching*, such as the *Wrong Order* half of *Episode: No Match*, and the half of *Media Server: No Match* that lists it, or says that *Media Server: No Match* does not list it. A card stays where it is until you load the page again. A file Plex has not moved yet when the task reads it waits for Plex: once every series is set, the task keeps running and reads each such series again 5, 15, 30, and 60 seconds after its change, all of them together, its progress line saying that it waits for Plex to show the new order, and it ends as soon as Plex shows every series it set, or after the read 60 seconds after the last change. A series Plex still has not moved by then is read again by {task:aaae34bd} 5 and 15 minutes after the change, and 2, 3, and 4 minutes after it as well, so the card counts the files within a minute of Plex moving them. The task runs one at a time, so when you set another order while it waits for Plex, it stops reading at once and the next change starts without waiting. For each series Plex had not moved yet, {task:aaae34bd} then makes the read the task would have made 60 seconds after the change, about a minute and a half after the task's last change, and its later reads follow as usual. Until a read finds Plex done, the series' card shows *Updating* in Plex's cell, with no count, and says when Tabularr reads the series again. From the read 60 seconds after the change on, a read that finds Plex still showing the same files otherwise, as the read before it did, ends *Updating* too, because Plex may never move a file it did not move since, as when the file was renamed on disk and Plex has not scanned it yet. The card then counts those files and a warning in the series' row under *Episode: Set in Media Servers* names them, while the later reads still look for them. After each of those reads, an open *Episode Matching* page draws the series' card again, so its count follows what Plex shows. A file Plex still shows otherwise after the last of those reads is named in a warning in the series' row under *Episode: Set in Media Servers*. Where Tabularr wrote a .plexmatch file for the series that gives its files their episodes in another order, the task empties that file after it sets the order and asks Plex to scan the series' folder, because Plex keeps the episodes such a file gave after the order changes. Undo writes the file's hints back when it returns the series to the order they are for, as long as the file is still the empty one Tabularr left, and asks Plex to scan the folder again. A .plexmatch file Tabularr did not write, or one changed since, is never touched.
5. It compares every account with the save and puts back what the change moved.

### What the dialog keeps

Reading a series asks Plex's server and Plex's metadata service up to twenty questions, a few at a time, so Tabularr keeps what it read of each series, and the dialog shows a kept series at once, with when it was read under its name, such as "Read 2 hours ago". When the dialog opens, Tabularr asks your Plex server in one request whether the series on the page you see changed, and reads again only those that did. A series read more than a week ago shows *Out of Date*, and *Read Again from* Plex reads the series on the page you see again.

*Look for New Orders* fetches the orders of the series whose page is open, or, with *Choose Several* on, of each checked series on the page you see, from TMDB and TVDB again, and asks Plex for a metadata refresh of the series, which is when Plex adds an order that TMDB offers. It runs as [a task of its own](look-for-new-orders.md), so you can keep using Tabularr while it works, and the line under the list says which series it is at. When it ends, the line says what it did and the dialog reads those series from Plex again. Plex takes a few seconds for each series, so an order it adds after that shows when you press *Read Again from* Plex or open the dialog again. Asking Plex for the refresh needs *Allow Setting Episode Orders* on the Plex connection, and when Plex doesn't take the request, the dialog says so with the reason Plex gave.

With several series, the dialog goes in two steps. In the first, you choose: each series takes a row of its own with *Series*, *Order Now*, *New Order* with its menu, *Result*, which says how many files are not right afterwards and of how many, such as "12 not right of 89", and *Review* at the end of the row.

The dialog starts with one series at a time. *Review* at the end of a series' row opens the series' page in place of the list, with every file before and after, so you can try an order and see what it does to each file. On that page, *Back* returns to the list, and *Review* moves to the second step for that series alone. *Review* in a row is off, and says why when you point at it, when Plex shows the series in the order chosen already, when no order is chosen yet, or when the series cannot be set.

For one series, a panel over the list names the server's library that holds it, such as *Plex Library*, with its number of episodes under it, then *Order Now* by the order's name, with *The library's default* under it when the series follows its library, and an arrow to *New Order*. An order the server no longer lists, or lists without a name, such as the library's order of a show Plex matched to nothing, is named as the series' card names it, such as *TMDB Aired*. When two or more media servers hold the series, the *Media Server* menu comes first in the panel. In the list, *File* gives each file's season and episode, and for a file the server matches to no episode, which Jellyfin and Emby number with nothing, the season and episode in its file name. *Shows Now* and *Will Show*, each led by the server's name, give the episode title of each episode, or its season and episode where no episode title is known. Jellyfin and Emby number each file by its name, so their *Will Show* takes the episode title from the episodes of the order that Tabularr holds, and says *Not known* for a file whose number the order lists no episode at. The dialog only changes an order. With the order the server shows the series in now chosen as *New Order*, it lists nothing, because *Set Order* has nothing to do. *Dry Run*, beside *Set Order*, writes what would change to the task's log and changes nothing. The files a server shows wrong have a [dialog of their own](/manual/media-table/episode-orders#files-a-media-server-shows-wrong), which a server's count on a series' card opens.

To set many series in one run, turn on *Choose Several* above the list. A box then stands before each series, every series starts unchecked, and *Review* at the bottom of the dialog, which names how many series are checked, such as "Review 4 Series", moves to the second step for every checked series. Turning *Choose Several* off keeps the checks for the next time you turn it on.

The second step lists the series to set, each with its new order, its libraries, and what happens to its watch history, and *Preserve Watch History for These Series* under the list. *Back* returns to the series' page, or with *Choose Several* on to the list, with every check and choice kept, *Dry Run* writes what would change to the task's log, and *Set Order* sets the order of every series listed. The task reads each series from Plex again before it sets anything, so what the dialog kept never decides what is set.

### The result of each file

| Result | What it means |
|---|---|
| *Stays right*, *Becomes right* | Plex shows the episode the file holds, by the episode ID of the match Tabularr is sure of, as a series' card under *Episode Matching* counts a file right. Tabularr is also sure of a match when the episode title or air date that Sonarr gives the file agrees with TMDB's or TVDB's, although Sonarr took that episode from the episode number in the file name |
| *Becomes wrong*, *Becomes unmatched* | Plex shows the right episode now, and a different one, or none, afterwards. These are red |
| *Stays wrong*, *Stays unmatched* | The order does not help this file |
| *Not known* | Neither the name nor an ID tells whether it is the right one, an ID agrees while the name Plex shows is that of another episode of the series, the own name of a file Sonarr does not manage names another episode than the one Sonarr has at its number and you have not chosen which one it holds, the name or an ID agrees but no match Tabularr is sure of names the episode ID Plex shows, so nothing compared the two, or on Jellyfin and Emby, the provider's order lists no episode at the file's number. A sentence over the list says how many files are not known and why |

*Not Right* lists every file that is shown wrong, or as no episode, afterwards. What a file holds comes from Sonarr and from the matches Tabularr is sure of, so a series Tabularr knows little about has many *Not known* files. You can still set the order. A file Sonarr manages holds the episode Sonarr has it on, and *File Holds* names that episode, such as "The Quicksand Girlfriend" for Happy Endings' S01E02 named "Bo Fight", so an order that shows Bo Fight at its number shows it wrong afterwards. Such a file name is out of date, and *Rename in Sonarr…* on the series' card gives the file the file name of the episode Sonarr has it on. Where the own name of a file Sonarr does not manage names another episode than the one Sonarr has at its number, *File Holds* names the episode the file's name gives, and the file is *Not known* until you choose its episode in *Choose Episodes*, which the *Choose Episodes…* button on the series' card opens. The series' card under *Episode Matching* counts each file the same way, so the files the dialog calls wrong afterwards are the files the card counts wrong once the order is set.

### Why do I need to save watch history?

Often you don't. An order that keeps every episode in its season leaves watch history as it is: Plex moves each file's watched mark, play count, resume position, and rating along with the file, so nothing is lost, and the dialog says "Watch history stays as it is, because each file keeps its own watch marks." instead of offering *Preserve Watch History for This Series*.

Two kinds of change can move watch history, and for them the dialog offers *Preserve Watch History for This Series*, checked.

- An episode changes season. Plex changes a series one season at a time, so an episode that moves to another season can take a place that an episode of a later season still holds, and the marks of both end up on one file. On a series where many episodes change season, this can mix the marks of one file in six, and setting the order back does not undo it. *Watch History Mixes* in the dialog names those files before anything changes, which are the files whose marks would mix if someone had watched them. The dialog reads nobody's watch history, because reading every account takes a long time on a server that many people use, and *Set Order* reads it when it saves it.
- The series is in two libraries, such as an HD and a 4K library. Plex keeps one order for the series on the whole server, so the second library shows the marks on the wrong episodes until Plex refreshes the metadata of the series there, as [A series in two libraries](#a-series-in-two-libraries) explains.

A save holds, for each file of the series and each account, the watched mark, the play count, the resume position, and the rating. It keeps them by the file and not by the order, so after the change Tabularr compares every file with the save and puts back only what moved. Anything someone played or rated since the save stays. The save is listed on {page:Settings.Backups}, and [Restore Watch History](restore-watch-history.md) can use it later.

Plex cannot be given a date, so a mark that is put back shows as watched today.

If the run is cut off before it puts the marks back, or Plex becomes unreachable, {task:6f3d725e} does it once Plex answers again. Until that is done, no other order is set for these series.

Putting marks back needs *Allow Writing Watch History* on the Plex connection. While it is off, the dialog says so under the box, and the task saves the marks and puts nothing back.

### A series in two libraries

Plex keeps a single order for a series across the whole server. Setting it in one library sets it in the other too, and the dialog names both, each on a line of its own in the *Libraries* column, where a long name is shortened and its whole name shows when you point at it. The two libraries share watched marks, and the marks in the second one sit on the wrong episodes until Plex has refreshed the metadata of the series there, so the task asks for that metadata refresh, and the reads after 1, 5, and 15 minutes see it end. A file Plex matched to nothing has separate marks in each library. Once the order matches it, both libraries show the same mark.

Setting an order in Plex empties the `.plexmatch` file that {task:1708a5da} wrote for the series. When another Plex server you connected reads the same folder, the dialog names that server and says how many files it then shows as the wrong episode.

The counts above the list count each file once when both libraries hold it, as two libraries over one folder do, so they match the filters, which count the library chosen under *Library*. Libraries that hold files of their own are counted apart, and each count names its library, such as "4 stay right in Series KIDS".

### Undo

*Episode: Set in Media Servers*, under *Episode Matching* on {page:ReviewMatches}, lists each series whose order Tabularr set, with the server it was set on in the *Server* column and what happened to its watched marks. *Undo…* sets the previous order back on that server, saving the marks first and restoring them afterwards. A series whose order someone changed on that server since then shows "Changed in" and the server's name, such as "Changed in Living Room since", and cannot be undone, and *Undo All…* leaves it alone.

A change belongs to the server it was made on, by the server's own ID, which Plex calls its machine identifier. Another server at the connection's address, such as one the connection was pointed at or a Plex installed anew, holds the same series under the same names, so the dialog says the change was made on another server and sends nothing. Undo works once the first server answers at the connection again. When that server will not come back, *Forget Earlier Server* in the connection's menu on [Connections](../settings/connections.md#forget-earlier-server) forgets the change. While the connection is paused, as *Connections* describes, no order is set and the run says why.

### Jellyfin and Emby

A Jellyfin or Emby server names its orders under "Display order" in a series' metadata editor. Jellyfin offers *Aired*, *Original Air Date*, *Absolute*, *DVD*, *Digital*, *Story Arc*, *Production*, *TV*, *Alternate*, *Regional*, and *Alternate DVD*, and Emby offers *Aired*, *Absolute*, and *DVD*. The dialog lists these under the server's own names, and a series' card under *Episode Matching* offers *Set in Jellyfin…* or *Set in Emby…* on an order the server lists. Tabularr reads the series' list of orders at each sync of the connection.

These servers number the episodes from your files and read the episode of each number from the provider the library fetches it from, TMDB or TVDB. On a series a server reads from TVDB, an order such as *DVD* is TVDB's order of that kind. On a series Jellyfin reads from TMDB, *DVD* and *Absolute* show TMDB's episode group of that type, so Tabularr offers one of TMDB's groups there only when TMDB has a single *DVD* or *Absolute* group for the series, because which of several Jellyfin takes is not known. Among TMDB's orders, Emby is set only to *Aired*. The card's panel says why for an order it does not set, and when the server reads the series from the other provider, the panel says how to change that in the library's settings.

1. The dialog reads the series from the server, with its "Display order" now, and fetches the provider's orders of the series again, as *Fetch Other Orders* does, because the server lists no order itself and shows a different order only after it has set it. What each file becomes comes from the order as the provider lists it then, and the dialog draws the series from that read until the series changes on the server, so the page asks the provider nothing more. Where the provider's order lists no episode at a file's number, Tabularr cannot tell which episode the server shows for that file, because the server may read one from elsewhere, so the file is *Not known* and a note over the list says so, such as "Tabularr cannot tell where 30 files go in TVDB's DVD order, because TVDB lists no episode for them in that order." A file is *Not known* too when Tabularr cannot match the episode the order lists at its number to the episode the file holds, because neither its title nor an ID agrees, and the note counts those files in a second sentence. When the provider does not answer, Tabularr tells no file's place in that order and the note says why and names that provider. Where no episode the server shows says whether it reads the series from TMDB or TVDB, Tabularr fetches the orders of both, and the note says that it does not know which one the server reads from.
2. The task sends the whole series back with the new "Display order", as the metadata editor does, and reads the series again to see that the server kept it. Emby drops an order it does not know without saying so, and the run then fails with the order the server kept, such as "Emby kept Aired for Paper Foxes (2018) rather than DVD."
3. The task fetches the provider's orders of the series again right before it sets the order, so what it says of each file comes from the order as the provider lists it now, and the files Tabularr cannot place are counted in that note rather than said to move.
4. The task asks the server for a metadata refresh of the series, which it would otherwise do by itself only about a hundred seconds later, and reads its episodes once. A file the server has not moved yet is read again after 1, 5, and 15 minutes, as on Plex. An episode that Jellyfin holds with only an IMDb ID or an ID of the other provider, or that Emby holds with no ID, counts as the episode the order lists when its ID, its title, or its air date agrees, so a warning names only files the server shows as another episode.

Jellyfin keeps each watched mark on its file, so a change of order moves none, and the dialog offers no *Preserve Watch History for This Series* there. Emby keeps a watched mark on the episode number instead, so a change can move marks to other files, and the dialog offers *Preserve Watch History for This Series* as it does for Plex, which saves the marks and puts back what the change moved. In Emby's *Absolute* order, the files of a later season take the numbers of season one, so Emby hides some of them as duplicates and their marks move. The dialog and the card's panel warn of this before you set *Absolute* on a series whose files carry more than one season, and setting *Aired* again brings the files back. Undo works as it does in Plex.

## What it needs

<!-- task:needs 79e7bc1a -->

- A Jellyfin or Emby connection with *Allow Setting Episode Orders* turned on under its permissions on {page:Settings.Connections}, to set the order on that server, and the key of an administrator, because only an administrator can change a series' metadata. On Emby, *Preserve Watch History for This Series* also needs *Allow Writing Watch History* on the connection, as [Jellyfin and Emby](#jellyfin-and-emby) explains.
- A Plex connection with *Allow Setting Episode Orders* turned on under Plex Permissions on {page:Settings.Connections}, where it starts off. The preview and the *Dry Run* button work without it.
- *Allow Writing Watch History* on the same connection, for *Preserve Watch History for This Series* to put marks back.
- With *Preserve Watch History for This Series* checked, plex.tv has to be reachable, because it lists the Home users and friends. If one of them cannot be read, no order is set, and the message names that account and says what to do. An account Plex gives Tabularr no access to is named, and the run goes on.
- The key of the account that owns the server. Plex refuses anyone else.
- `metadata.provider.plex.tv` reachable from Tabularr. A series is left out when Tabularr cannot reach that address.

<!-- fold What leaves your network? -->
A Plex server only answers in the order a series follows now. Which episodes another order has is known to Plex's own metadata service, the same one your server asks. Tabularr sends it the IDs of the show and its seasons, the order, your server's ID, and the key of your Plex connection. It sends no file names and nothing about what anyone watched.
<!-- /fold -->

## Options

<!-- task:options 79e7bc1a -->

| Option | What it does |
|---|---|
| *New Order* | The orders Plex offers for this series, and *Library Default* |
| *Closest Order of Each Series* | The order with the most episodes at the same episode number, of TMDB or of TVDB, whichever the media server reads the series from, where the server offers it |
| *TVDB as Now* | What *Pin to TVDB* does |
| *Preserve Watch History for This Series* | Saves every account's marks on the series before the change and puts back what the change moved. It shows only when the change can move watch history, and with several series it covers only those whose change can |
| *Choose Several* | Shows a box before each series of the list, so *Review* moves to the second step for every checked series rather than for the one whose page is open |
| *Dry Run* | Compares the one series the dialog opened on, or every series listed in the second step, and writes the result to the task's log. Nothing changes. *Edit Options…* in the dry run's task monitor opens this dialog again on the same media server and series, each in the order it was to follow, and nothing changes until you press a button of the dialog |

## What it skips

<!-- task:skips 79e7bc1a -->

A series whose order the server does not offer is left out, and so is one that Plex matched to nothing or holds as two different shows, and one that the server now matches to another show because someone matched it again in the server, even when Tabularr read the server since, or because the server's list of the order holds none of the series' episodes, as when a show of the same title and year took the series' place. The reason says to choose *Fix Match*, or *Identify* in Jellyfin and Emby, on the series in the server where that show is wrong. Plex sometimes gives the same show a new ID of its own with another year, which looks like a match to another show, so the next sync of that Plex reads the list of the series' order for the new ID, and where that list holds episodes of the series, Tabularr takes the new ID, title, and year, so the next run sets the order. Where Plex cannot give that list, the series stays left out until a sync of Plex reads it. Until a sync has checked the new ID, the run says only that Plex shows the series under a new ID and that the next sync checks it. When you open the dialog for such a series, the dialog reads that list itself and says what it found: that Plex matches the series to another show, that the new ID is the same show and the next sync of Plex takes it, or that Tabularr could not check, and why. The closing line names the first three for each reason and counts the rest, and the run's log names every one. A series that {task:3b3ffe32} or a .plexmatch task is working on is left out, and so is one whose watch history is being put back. *Pin to TVDB* leaves out a series with an order of its own, one that follows TMDB today, and one whose libraries follow different orders.

## What overrides it

<!-- task:overrides 79e7bc1a -->

Nothing overrides it. It has no schedule and no setting of its own, so the choices in its dialogs decide each run, and only those dialogs start it.

## Pitfalls and quirks

### Plex lists only some of TMDB's orders

Plex adds them when it refreshes the metadata of a series. When Plex lists no TMDB order for a series but TMDB's own, the dialog says so, and its *Refresh in Plex* button asks Plex for a metadata refresh of the series. An order Plex does not offer is never sent, because Plex would accept it and then match none of the episodes.

### A server that does not answer

The dialog and the run name the connection, with the address and why, such as "Lab Jellyfin did not answer, so Tabularr could not read the series there. Nothing is accepting connections at 192.168.1.20:8096." A server the connection monitor already found unavailable is not asked, and the dialog says since when.

### Accounts that cannot be put back

When the order is set, the task names each account whose marks can be neither saved nor restored, such as a friend who has not accepted the invitation yet. An order change moves their marks all the same.

### Plex no longer gets new data from TVDB
<!-- earlier name: after-december-3-2026 -->

Since December 3, 2026, Plex gets no new data from TVDB. Plex still offers TVDB's orders, and you can still set a series to one of them, in Plex or here. What Plex already holds for a series stays, and the change is about what comes after: episodes added and changes made at TVDB after that day do not reach Plex in TVDB's orders. That matters for a series that has not ended, so the dialog warns before you choose one of them for such a series, and the dialog of *Pin to TVDB* says the same of a pinned series. [Plex after TVDB](../../guides/connections/plex-after-thetvdb.md) explains which of your series that touches and what each way forward costs.

### It takes a while

Plex takes 2 to 14 seconds per series, and Tabularr waits for each one, so a run over several hundred series takes an hour or more. You can cancel it at any time: {task:6f3d725e} puts back the marks of the series that was being changed.

## Examples

```text title="Closing line"
The order of 138 series is set. The watch history of 135 series is as saved. Paper Foxes (2018): 2 marks put back, 1 mark not put back. Robot Nursery (2021) was left out. Plex no longer lists this order.
```
