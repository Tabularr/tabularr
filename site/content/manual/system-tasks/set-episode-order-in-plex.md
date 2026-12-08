---
title: Set Episode Order in Plex
description: Set Episode Order in Plex sets the order a series follows in Plex, shows what every episode becomes first, saves and restores what people watched, and can be taken back.
order: 34
covers:
  - task:79e7bc1a
  - src/Tasks/System/SetEpisodeOrderSystemTask.php
  - src/MediaServer/EpisodeOrders
  - src/Connections/Plex/EpisodeOrders
  - src/Web/Controllers/SetEpisodeOrderController.php
  - src/Web/Services/SetEpisodeOrderPreview.php
  - src/Web/Presenters/OrderPreview.php
  - src/Web/Views/partials/set-episode-order
  - src/Web/Views/partials/review-matches-order-changes.php
  - web/assets/js/app/set-episode-order.js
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

Use it when Plex numbers a series' episodes in a different order than your files do, or to keep an ended series on TVDB's order when you change a library's default. [Episode orders](../media-table/episode-orders.md) explains what an order is and which of your series are affected.

## What it does

It sets the episode order of a series on your Plex server, like "Episode ordering" in a show's advanced settings in Plex, for one series or for hundreds at once. No file on your disks changes.

| Dialog | Where it opens | What it asks of each series |
|---|---|---|
| *Set Episode Order in Plex* | *Set in Plex…* on {page:ReviewMatches}, on its *Episode: Order Found* group, and in the Plex panel of an order whose name you click on a series' card under *Episode Matching*. *Set in Plex* in *Compare Episodes*, when Plex shows a file wrong in the order or a watch mark can move, opens it with the files that change shown and a *Back* to the list. *Set Episode Order in Plex…* under *Edit* in a series' ⋯ menu and in the right-click menu of the media table | The order you choose |
| *Pin to TVDB* | *Pin to TVDB…* on the *Episode: Kept on TVDB* group, and under *Edit* in the right-click menu of several series | The TVDB order it follows through its library today, set on the series itself |
| *Undo Episode Order* | *Undo…* and *Undo All…* under *Set in Plex* | The order from before |

## How it works

<!-- task:summary 79e7bc1a -->

1. The dialog reads the series from Plex, with the orders Plex offers for it at that moment, under Plex's own names. Plex adds "Deprecated" to the name of an order it no longer offers, and the dialog leaves the word out and says "Plex stopped offering it" under *Order Now* instead, so an order has one name in every column. While the dialog reads, it says so, and after a few seconds it adds that a series with many episodes takes longer to read. Tabularr keeps what it read, so the next time you open the dialog it shows the series at once, as [What the dialog keeps](#what-the-dialog-keeps) explains.
2. It asks Plex's metadata service which episode the chosen order puts at each file's number, and lists every file before and after. With several series the dialog shows twenty at a time and reads only the page you see, five series in each request, one request after another. A series whose read gets no answer, such as when the connection to Tabularr drops for a moment, says "Tabularr could not read this series." in its row, the reading goes on with the next series, and the dialog says at the end how many series it could not read. Such a series is still set to the order you choose, because the task reads it again when it runs.
3. With *Preserve Watch History for This Series* checked, the task saves what every account has watched of each series whose change can move watch marks, in a single save, and reads the accounts a few at a time. A series whose episodes all keep their season is not saved, and neither is a series *Pin to TVDB* sets in a single library, because a pin moves no episode.
4. It reads each series again, and when the run saves several, the watch history of each one it saved too, so a mark set since the start goes to the right episode. If the watch history cannot be read then, the series is left out. It sets the order and waits until Plex shows it, asking Plex every half second whether it is still updating that series, so a series Plex changes at once is done in a second or two. Plex updating something else, such as a library it refreshes, does not hold the wait, and the task's log names each update of the series it waited for.
5. It compares every account with the save and puts back what the change moved.

### What the dialog keeps

Reading a series asks Plex's server and Plex's metadata service up to twenty questions, a few at a time, so Tabularr keeps what it read of each series, and the dialog shows a kept series at once, with when it was read under its name, such as "Read 2 hours ago". When the dialog opens, Tabularr asks your Plex server in one request whether the series on the page you see changed, and reads again only those that did. A series read more than a week ago shows *Out of Date*, and *Read Again from Plex* reads the series on the page you see again. *Set in Plex* in *Compare Episodes* never uses a kept series: it reads the series from Plex when you press it, so an order you changed in Plex itself counts.

*Look for New Orders* fetches the orders of the series whose page is open, or, with *Choose Several* on, of each checked series on the page you see, from TMDB again, and asks Plex to refresh the series, which is when Plex adds an order that TMDB offers. It runs as [a task of its own](look-for-new-orders.md), so you can keep using Tabularr while it works, and the line under the list says which series it is at. When it ends, the line says what it did and the dialog reads those series from Plex again. Plex takes a few seconds for each series, so an order it adds after that shows when you press *Read Again from Plex* or open the dialog again. Asking Plex for the refresh needs *Allow Setting Episode Orders* on the Plex connection, and when Plex doesn't take the request, the dialog says so with the reason Plex gave.

With several series, the dialog goes in two steps. In the first, you choose: each series takes a row of its own with *Series*, *Order Now*, *New Order* with its menu, *Result*, which says how many files are not right afterwards and of how many, such as "12 not right of 89", and *Review* at the end of the row.

The dialog starts with one series at a time. *Review* at the end of a series' row opens the series' page in place of the list, with every file before and after, so you can try an order and see what it does to each file. On that page, *Back* returns to the list, and *Review* moves to the second step for that series alone. *Review* in a row is off, and says why when you point at it, when Plex shows the series in the order chosen already, when no order is chosen yet, or when the series cannot be set.

To set many series in one run, turn on *Choose Several* above the list. A box then stands before each series, every series starts unchecked, and *Review* at the bottom of the dialog, which names how many series are checked, such as "Review 4 Series", moves to the second step for every checked series. Turning *Choose Several* off keeps the checks for the next time you turn it on.

The second step lists the series to set, each with its new order, its libraries, and what happens to its watch history, and *Preserve Watch History for These Series* under the list. *Back* returns to the series' page, or with *Choose Several* on to the list, with every check and choice kept, *Dry Run* writes what would change to the task's log, and *Set Order* sets the order of every series listed. The task reads each series from Plex again before it sets anything, so what the dialog kept never decides what is set.

### The result of each file

| Result | What it means |
|---|---|
| *Stays right*, *Becomes right* | Plex shows the episode the file holds |
| *Becomes wrong*, *Becomes unmatched* | Plex shows the right episode now, and a different one, or none, afterwards. These are red |
| *Stays wrong*, *Stays unmatched* | The order does not help this file |
| *Not known* | Neither the name nor an ID tells whether it is the right one |

*Not Right* lists every file that is shown wrong, or as no episode, afterwards. What a file holds comes from Sonarr and from the matches Tabularr is sure of, so a series Tabularr knows little about has many *Not known* files. You can still set the order.

### Why do I need to save watch history?

Often you don't. An order that keeps every episode in its season leaves watch history as it is: Plex moves each file's watched mark, play count, resume position, and rating along with the file, so nothing is lost, and the dialog says "Watch history stays as it is, because no file becomes a different episode." instead of offering *Preserve Watch History for This Series*.

Two kinds of change can move watch history, and for them the dialog offers *Preserve Watch History for This Series*, checked.

- An episode changes season. Plex changes a series one season at a time, so an episode that moves to another season can take a place that an episode of a later season still holds, and the marks of both end up on one file. On a series where many episodes change season, this can mix the marks of one file in six, and setting the order back does not undo it. *Watch History Mixes* in the dialog names those files before anything changes, which are the files whose marks would mix if someone had watched them. The dialog reads nobody's watch history, because reading every account takes a long time on a server that many people use, and *Set Order* reads it when it saves it.
- The series is in two libraries, such as an HD and a 4K library. Plex keeps one order for the series on the whole server, so the second library shows the marks on the wrong episodes until Plex refreshes the series there, as [A series in two libraries](#a-series-in-two-libraries) explains.

A save holds, for each file of the series and each account, the watched mark, the play count, the resume position, and the rating. It keeps them by the file and not by the order, so after the change Tabularr compares every file with the save and puts back only what moved. Anything someone played or rated since the save stays. The save is listed on {page:Settings.Backups}, and [Restore Watch History](restore-watch-history.md) can use it later.

Plex cannot be given a date, so a mark that is put back shows as watched today.

If the run is cut off before it puts the marks back, or Plex becomes unreachable, {task:6f3d725e} does it once Plex answers again. Until that is done, no other order is set for these series.

Putting marks back needs *Allow Writing Watch History* on the Plex connection. While it is off, the dialog says so under the box, and the task saves the marks and puts nothing back.

### A series in two libraries

Plex keeps a single order for a series across the whole server. Setting it in one library sets it in the other too, and the dialog names both, each on a line of its own in the *Libraries* column, where a long name is shortened and its whole name shows when you point at it. The two libraries share watched marks, and the marks in the second one sit on the wrong episodes until Plex has refreshed the series there, so the task asks for that refresh and waits for it. A file Plex matched to nothing has separate marks in each library. Once the order matches it, both libraries show the same mark.

### Undo

*Set in Plex*, under *Episode Matching* on {page:ReviewMatches}, lists each series whose order Tabularr set, with what happened to its watched marks. *Undo…* sets the previous order back, saving the marks first and restoring them afterwards. A series whose order someone changed in Plex since then cannot be undone, and *Undo All…* leaves it alone.

A change belongs to the Plex server it was made on, by its machine identifier. Another server at the connection's address, such as one the connection was pointed at or a Plex installed anew, holds the same series under the same names, so the dialog says the change was made on another server and sends nothing. Undo works once the first server answers at the connection again. When that server will not come back, *Forget Earlier Server* in the connection's menu on [Connections](../settings/connections.md#forget-earlier-server) forgets the change. While the connection is paused, as *Connections* describes, no order is set and the run says why.

## What it needs

<!-- task:needs 79e7bc1a -->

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
| *Closest Order of Each Series* | The TMDB order with the most files at the same episode number, where Plex offers it |
| *TVDB as Now* | What *Pin to TVDB* does |
| *Preserve Watch History for This Series* | Saves every account's marks on the series before the change and puts back what the change moved. It shows only when the change can move watch history, and with several series it covers only those whose change can |
| *Choose Several* | Shows a box before each series of the list, so *Review* moves to the second step for every checked series rather than for the one whose page is open |
| *Dry Run* | Compares every series listed in the second step and writes the result to the task's log. Nothing changes |

## What it skips

<!-- task:skips 79e7bc1a -->

A series whose order Plex does not offer is left out, and so is one that Plex matched to nothing or holds as two different shows. The closing line names the first three for each reason and counts the rest, and the run's log names every one. A series that {task:3b3ffe32} or a .plexmatch task is working on is left out, and so is one whose watch history is being put back. *Pin to TVDB* leaves out a series with an order of its own, one that follows TMDB today, and one whose libraries follow different orders.

## What overrides it

<!-- task:overrides 79e7bc1a -->

Nothing overrides it. It has no schedule and no setting of its own, so the choices in its dialogs decide each run, and only those dialogs start it.

## Pitfalls and quirks

### Plex lists only some of TMDB's orders

Plex adds them when it refreshes a series. When Plex lists no TMDB order for a series but TMDB's own, the dialog says so, and its *Refresh in Plex* button asks Plex to refresh the series. An order Plex does not offer is never sent, because Plex would accept it and then match none of the episodes.

### Accounts that cannot be put back

When the order is set, the task names each account whose marks can be neither saved nor restored, such as a friend who has not accepted the invitation yet. An order change moves their marks all the same.

### Plex no longer gets new data from TVDB

Since December 3, 2026, Plex gets no new data from TVDB. What Plex already holds for a series stays, and the change is about what comes after, which is new seasons and new episodes. What Plex does with a series pinned to TVDB since then is not known yet, and the dialog of *Pin to TVDB* says so. [Plex after TVDB](../../guides/connections/plex-after-thetvdb.md) explains which of your series that touches and what each way forward costs.

### It takes a while

Plex takes 2 to 14 seconds per series, and Tabularr waits for each one, so a run over several hundred series takes an hour or more. You can cancel it at any time: {task:6f3d725e} puts back the marks of the series that was being changed.

## Examples

```text title="Closing line"
The order of 138 series is set. The watch history of 135 series is as saved. Paper Foxes (2018): 2 marks put back, 1 mark not put back. Robot Nursery (2021) was left out. Plex does not offer the order.
```
