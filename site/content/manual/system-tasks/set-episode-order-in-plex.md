---
title: Set Episode Order in Plex
description: Set Episode Order in Plex sets the order a series follows in Plex, shows what every episode becomes first, saves and restores what people watched, and can be taken back.
order: 53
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

Use it when Plex numbers a series' episodes in a different order than your files do, or to keep an ended series on TVDB's order when you change a library's default. [Episode orders](/manual/media-table/episode-orders) explains what an order is and which of your series are affected.

## What it does

It sets the episode order of a series on your Plex server, like "Episode ordering" in a show's advanced settings in Plex, for one series or for hundreds at once. No file on your disks changes.

| Dialog | Where it opens | What it asks of each series |
|---|---|---|
| *Set Episode Order in Plex* | *Set in Plex…* on {page:ReviewMatches}, on its *Ready to Switch* group, in the ways out of a row under *Needs You*, in *Compare Episodes*, and on the *Order* tab. The name of an order in a series' season table, which opens the dialog with that order chosen. *Set Episode Order in Plex…* under *Edit* in a series' ⋯ menu and in the right-click menu of the media table | The order you choose |
| *Pin to TVDB* | *Pin to TVDB…* on the *Ended, Shows Right* group, and under *Edit* in the right-click menu of several series | The TVDB order it follows through its library today, set on the series itself |
| *Undo Episode Order* | *Undo…* and *Undo All…* under *Changed in Plex* | The order from before |

## How it works

<!-- task:summary 79e7bc1a -->

1. The dialog reads the series from Plex, with the orders Plex offers for it at that moment, under Plex's own names. Tabularr keeps what it read, so the next time you open the dialog it shows the series at once, as [What the dialog keeps](#what-the-dialog-keeps) explains.
2. It asks Plex's metadata service which episode the chosen order puts at each file's number, and lists every file before and after. With several series the dialog shows twenty at a time and reads only the page you see, five series in each request, one request after another. A series whose read gets no answer, such as when the connection to Tabularr drops for a moment, says "Tabularr could not read this series." in its row, the reading goes on with the next series, and the dialog says at the end how many series it could not read. Such a series is still set to the order you choose, because the task reads it again when it runs.
3. With *Preserve Watch History for This Series* checked, the task saves what every account has watched of each series whose change can move watch marks, in a single save. A series whose episodes all keep their season is not saved.
4. It reads each series again, and when the run saves several, the watch history of each one it saved too, so a mark set since the start goes to the right episode. If the watch history cannot be read then, the series is left out. It sets the order and waits until Plex shows it.
5. It compares every account with the save and puts back what the change moved.

### What the dialog keeps

Reading a series asks Plex's server, Plex's metadata service, and plex.tv up to twenty questions, which makes a dialog of a hundred series take minutes. So Tabularr keeps what it read of each series, and the dialog shows a kept series at once, with when it was read under its name, such as "Read 2 hours ago". While a series is read, the busy spinner turns beside the words that say so, and while another order of a series is read, what it replaces stays in sight under a dimmed cover.

With one series, the dialog shows the libraries that hold it, the order Plex uses now, and *New Order* in a strip over the list, each over the column it changes, so *Order Now* stands over *Plex Shows Now* and *New Order* over *Plex Will Show*. Only the list scrolls, so the strip, the filters, *Preserve Watch History for This Series*, and the messages stay in sight. Each file takes one line, and a text that doesn't fit is cut, with all of it when you hold the mouse over it. *Watch History* puts a mark that would mix first and the accounts after it. *Read Again from Plex* turns its arrows and says "Reading from Plex…" until the series is read again.

The dialog asks plex.tv for the list of the server's accounts once each time it opens, and every page and check after that uses the same list for two minutes, so paging through a hundred series asks plex.tv once rather than on every page.

When the dialog opens, Tabularr asks your Plex server in one request whether the series on the page you see changed: whether Plex refreshed one, found new episodes, offers other orders for it, or holds other watched marks for the connection's account, and whether a scan found the series in another Plex library or no longer finds it in one. Tabularr reads a series that changed again, and shows one that did not as it was kept, which asks Plex's metadata service, TMDB, and TVDB nothing.

A series read more than a week ago shows *Out of Date*, because Plex can change things that one request cannot see, such as the marks of another account. With several series, *Out of Date* stands beside the series' name, and *Read Again from Plex* above the list reads every series on the page you see again.

With several series, the dialog goes in two steps. In the first, you choose: each series takes a row of its own with *Series*, *Order Now*, *New Order* with its menu, and *Result*. *Order Now* gives the name of the order first, such as "The Movie Database (Aired), the library's default", on up to two lines. *Result* sums the series up: how many files are not right afterwards and of how many, such as "12 not right of 89", or how many are not known yet, or that every file is right. The note that each series is read from Plex again when the task runs stands at the top of the dialog, and the progress of the page stays on the line of the buttons above the list. *Cancel* and *Review* are at the foot, and *Review* names how many series are checked, such as "Review 4 Series".

The arrow before a series' name opens its episodes in place of the list, inside the same dialog, under a line that leads back, such as "All Series > Bleach (2004)". The series' *New Order* menu stands above its episodes, so you can try an order and see what it does to each file, and the order you try there becomes the series' new order in the list. *Back*, or *All Series* in that line, returns to the list where you left it, with every check and choice kept.

*Review* moves to the second step, which lists only the checked series, each with its new order, its libraries, and what happens to its watch history, and *Preserve Watch History for These Series* under the list. A new order's name that doesn't fit breaks before its parenthesis, so "The Movie Database" stands over "(Production Seasons)". *Back* returns to the first step with every check and choice kept, *Dry Run* writes what would change to the task's log, and *Set Order* sets the order of every series listed.

*Look for New Orders*, above the list and beside a single series, fetches the orders of each checked series on the page you see from The Movie Database again, as *Fetch Other TMDB Orders* on a series' *Order* tab does, and asks Plex to refresh the series, which is when Plex adds an order that The Movie Database offers. It asks only when you press it. Plex takes a few seconds for each series, so an order it adds afterwards shows when you press *Read Again from Plex* or open the dialog again. Asking Plex for the refresh needs *Allow Setting Episode Orders* on the Plex connection. When Plex doesn't take the request, the dialog says so with the reason Plex gave.

<!-- fold How do pages, checks, and Set Order work together? -->
Every series starts unchecked when the dialog opens, so *Review* stays off until you check at least one series. The box in the header of the list checks every series the chosen filter shows, on every page and not only the page you see, and a second click unchecks them all. A series that cannot be set has a grayed-out box, and the box in the header never checks it. When only some of the series the filter shows are checked, the box in the header shows a dash. Your checks stay when you move to another page or choose another order for every series, and *Review* lists every checked series on every page, which *Set Order* sends. The second step lists a checked series that was not read yet with a sentence that says so. The filters count every series from what Tabularr kept, and *Not Read Yet* counts the series Tabularr has not read yet. A series that was not read yet is sent with the order chosen for all of them, because the task reads every series from Plex again before it sets anything, so what the dialog kept never decides what is set. A series whose order *Set Order* changed counts as not read yet afterwards, and so does a series kept under another best fit than the one Tabularr counts now, which a fetch from TMDB can change.

Tabularr keeps these reads in `runtime.db`, the database of things Tabularr can read again, and forgets a read after thirty days. Losing that file only means the series are read from Plex again.
<!-- /fold -->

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

- An episode changes season. Plex changes a series one season at a time, so an episode that moves to another season can take a place that an episode of a later season still holds, and the marks of both end up on one file. In testing, this mixed the marks of 2 of the 62 files of Samurai Jack, 8 of the 54 files of Superman, and 16 of the 91 files of Justice League, and setting the order back did not undo it. *Watch History Mixes* in the dialog names those files and the accounts before anything changes.
- The series is in two libraries, such as an HD and a 4K library. Plex keeps one order for the series on the whole server, so the second library shows the marks on the wrong episodes until Plex refreshes the series there, as [A series in two libraries](#a-series-in-two-libraries) explains.

A save holds, for each file of the series and each account, the watched mark, the play count, the resume position, and the rating. It keeps them by the file and not by the order, so after the change Tabularr compares every file with the save and puts back only what moved. Anything someone played or rated since the save stays. The save is listed on {page:Settings.Backups}, and [Restore Watch History](restore-watch-history.md) can use it later.

Plex cannot be given a date, so a mark that is put back shows as watched today.

If the run is cut off before it puts the marks back, or Plex becomes unreachable, {task:6f3d725e} does it once Plex answers again. Until that is done, no other order is set for these series.

Putting marks back needs *Allow Writing Watch History* on the Plex connection. While it is off, the dialog says so under the box, and the task saves the marks and puts nothing back.

### A series in two libraries

Plex keeps a single order for a series across the whole server. Setting it in one library sets it in the other too, and the dialog names both, each on a line of its own in the *Libraries* column, where a long name is shortened and its whole name shows when you point at it. The two libraries share watched marks, and the marks in the second one sit on the wrong episodes until Plex has refreshed the series there, so the task asks for that refresh and waits for it. A file Plex matched to nothing has separate marks in each library. Once the order matches it, both libraries show the same mark.

### Undo

*Changed in Plex*, under *Episode Matching* on {page:ReviewMatches}, lists each series whose order Tabularr set, with what happened to its watched marks. *Undo…* sets the previous order back, saving the marks first and restoring them afterwards. A series whose order someone changed in Plex since then cannot be undone, and *Undo All…* leaves it alone.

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
| *Best Fit of Each Series* | The TMDB order with the most files at their own number, where Plex offers it |
| *TVDB as Now* | What *Pin to TVDB* does |
| *Preserve Watch History for This Series* | Saves every account's marks on the series before the change and puts back what the change moved. It shows only when the change can move watch history, and with several series it covers only those whose change can |
| *Dry Run* | Compares every checked series and writes the result to the task's log. Nothing changes |

## What it skips

<!-- task:skips 79e7bc1a -->

A series whose order Plex does not offer is left out, and so is one that Plex matched to nothing or holds as two different shows. The closing line names the first three for each reason and counts the rest, and the run's log names every one. A series that {task:3b3ffe32} or a .plexmatch task is working on is left out, and so is one whose watch history is being put back. *Pin to TVDB* leaves out a series with an order of its own, one that follows TMDB today, and one whose libraries follow different orders.

## What overrides it

<!-- task:overrides 79e7bc1a -->

Only its dialogs start it.

## Pitfalls and quirks

### Plex lists only some of TMDB's orders

Plex adds them when it refreshes a series, and *Refresh in Plex* in the dialog asks it to. An order Plex does not offer is never sent, because Plex would accept it and then match none of the episodes.

### Accounts that cannot be put back

The dialog names each account whose marks can be neither saved nor restored, such as a friend who has not accepted the invitation yet. An order change moves their marks all the same.

### Since December 3, 2026

Plex stopped offering TVDB data on December 3, 2026, and has said that the TVDB data a series already has stays. What it does with a series pinned to TVDB since then is not known yet, and the dialog of *Pin to TVDB* says so.

### It takes a while

In testing, Plex took 2 to 14 seconds per series, and Tabularr waits for each one, so a run over several hundred series takes an hour or more. You can cancel it at any time: {task:6f3d725e} puts back the marks of the series that was being changed.

## Examples

```text title="Closing line"
The order of 138 series is set. The watch history of 135 series is as saved. Paper Foxes (2018): 2 marks put back, 1 mark not put back. Robot Nursery (2021) was left out. Plex does not offer the order.
```
