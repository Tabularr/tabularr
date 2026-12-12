---
title: Episode orders
description: See which episode order of TMDB or TVDB has the files of each series at the same episode number, set it in Tabularr and on your media servers, compare episodes side by side, and find the files a media server shows as the wrong episode.
order: 9
parent: metadata-matches
where:
  - Metadata Matches
  - Media Table
covers:
  - src/Web/Controllers/EpisodeOrderController.php
  - src/Web/Services/EpisodeOrderReview.php
  - src/Web/Services/WrongEpisodeReview.php
  - src/Web/Repositories/EpisodeOrderReviewRepository.php
  - src/Web/Presenters/EpisodeOrderGroup.php
  - src/Web/Presenters/EpisodeOrderLine.php
  - src/Web/Presenters/EpisodeOrderReviewRow.php
  - src/Web/Presenters/EpisodeCompareRow.php
  - src/Web/Presenters/EpisodeOrderReaches.php
  - src/Web/Presenters/EpisodeOrderReach.php
  - src/Web/Views/partials/review-matches-order-card.php
  - src/Web/Presenters/EpisodeServerShows.php
  - src/Web/Views/partials/review-matches-orders.php
  - src/Web/Views/partials/review-matches-wrong.php
  - src/Web/Views/partials/review-matches-seasons.php
  - src/Web/Views/partials/review-matches-season-picker.php
  - web/assets/js/app/review-matches-seasons.js
  - src/Web/Views/partials/media-detail/episode-orders.php
  - src/Web/Views/partials/episode-compare-modal.php
  - src/Web/Views/partials/episode-compare-body.php
  - web/assets/js/app/episode-compare.js
  - src/MetadataProvider/EpisodeOrders
  - src/MetadataProvider/NextEpisode
  - src/Web/Services/NextEpisodeWarning.php
  - src/Library/EpisodeGuard
  - src/Tasks/System/EpisodeMismatchNotifier.php
  - setting:episode_guard.another_episode
  - setting:episode_guard.not_matched
help:
  - dialog:compare-episodes
buttons:
  - Hide
  - Undo…
---

## Why a series can have the wrong episodes

A series can be split into seasons in more than one way. TVDB may call an episode season 2 episode 1 while TMDB calls the same one season 1 episode 13. Your files have one number, the one Sonarr gave them, so a server that uses the other numbering shows the wrong episode, or none.

When a file name holds the episode title, such as `Baywatch (1989) - S01E02 - In Deep.mkv`, Tabularr matches the file to the episode that title names, even when Sonarr and your media servers put it on the episode at its number, because the title is the one part of the file name that tells what the file holds. The title may name an episode of another season or a special, and two files may hold the two halves of one long episode. A title that only resembles another episode, such as "Pilot Program" beside an episode titled "Pilot", leaves the file on its own number, and a title such as "Episode 5" names nothing.

<!-- fold What is an episode order? -->
An order is one way to number a series' episodes. *Aired* is the order they were broadcast in. A DVD may put them in a different order, and some sites number every episode in one long run, which is called *Absolute*. TMDB also lets people add their own orders, such as one with the seasons split the way TVDB splits them. The episodes are the same in each. Only their numbers differ.
<!-- /fold -->

*Episode Matching* on {page:ReviewMatches} shows how many files of each of your series every order of TMDB and TVDB has at the same episode number, and which order comes closest for each series.

## The Episode Matching area

Each series with files is in one group, and each group shows how many series it has. The groups are listed down the left side of the page in the order to work through them.

| Group | What it means for you |
|---|---|
| *Episode: No Match* | The order Tabularr numbers the series by doesn't have every file at the same episode number. A switch at the start of the line that holds *Compare* and the search moves between its two halves, *Wrong Order* and *No Perfect Match*, and each half shows how many series it has |
| *Wrong Order*, a half of *Episode: No Match* | Another order of TMDB or TVDB has every file at the same episode number, but Tabularr numbers the series by another order. Click that order's name on the series' card to see [what that order would do](#what-an-order-would-do), and *Set in Tabularr* in its *Tabularr* panel numbers the series by it |
| *No Perfect Match*, a half of *Episode: No Match* | Every order of TMDB and TVDB numbers some of the files differently, so Tabularr shows some of its files as the wrong episode in whichever order it uses. Click an order's name on the series' card to see [what that order would do](#what-an-order-would-do) in Tabularr, on each media server, in your files, and on its provider |
| *Episode: No Episode Number* | A file of the series has no episode number in its name, such as `Season 01/The Lonely Pride.mkv`, so Tabularr matches it to no episode. The series' card lists each such file with its path. Rename the file with its season and episode, such as S01E03, and Tabularr places it at the next scan. Tabularr never guesses the episode from the episode's title in the name |
| *Episode: Missing a Match* | The series has no match on TMDB or on TVDB, so Tabularr holds none of its episodes. Match it in the *Title Matching* area of [Metadata Matches](metadata-matches.md), or add the series to TMDB or TVDB if neither has it |
| *Episode: Not Fetched* | It is matched on TMDB or TVDB, but a scan hasn't fetched its episodes yet. If the last fetch failed, the row says why. If the matched ID is wrong, choose another in the *Title Matching* area |
| *Episode: No Episodes* | The page of the series on the provider it is matched on lists no episodes, or you marked the series as not on that provider. Add the episodes on the provider, or choose *Clear Decision* on the series' *Overview* tab |
| *Episode: Matched* | The order Tabularr numbers the series by, of TMDB or TVDB, has every file at the same episode number, whatever a media server shows. Nothing to do in Tabularr. What each media server shows is under [Media Server Matching](#media-server-matching) |
| *Episode: Hidden* | The series you hid. *Unhide* puts a series back in its group |
| *Episode: Set by You* | The series whose episode order you set in Tabularr, the newest first, with the order and when you set it. While Tabularr fetches the episodes in that order, a spinner says so, and if the fetch failed, a red line says why. *Undo* hands the series back to the order Tabularr chooses itself |
| *Episode: Set in Media Servers* | Tabularr set the order a media server shows the series in, and the list names the server. Its *Result* is a badge, *Set* or *Warning*, with a sentence under it that names the files the server's list of the order puts at another episode or leaves out, says how many files the server does not show in the new order yet, and says what became of the watch marks. A series whose files the list puts elsewhere shows *Warning*, because those files need a look on the server. *Undo…* puts back the order it had before on that server |

![The *Wrong Order* half of *Episode: No Match*, with Slam Dunk, an anime that TMDB's Saga Española order has at the same episode numbers, open on that order](shot:episode-orders "Wrong Order, a half of Episode: No Match, with Slam Dunk open on TMDB Saga Española, the order that has all 101 of its files at the same episode number. For each order the series shows how many of its files are at the same episode number, whether each media server that holds the series offers it, and how many episodes it holds in each season. The order whose name was clicked has the highlight, and the panels under the table say what it would do in Tabularr, on each media server, in the files, and on the order's provider.")

*Episode: No Episode Number*, *Episode: Missing a Match*, *Episode: Not Fetched*, *Episode: Hidden*, *Episode: Set by You*, and *Episode: Set in Media Servers* only show when they have a series in them. A series under *Episode: No Episode Number*, *Episode: Set by You*, or *Episode: Set in Media Servers* is in its own group too, and its card names that group.

The search field above the list keeps the series of the group you are on whose name, year, or folder name holds the text you type, as the [search in Metadata Matches](metadata-matches.md#the-title-matching-views) does. *Export Table as CSV* saves the series of the group that the search keeps, so the file holds what the page shows.

### The season table

The line under a series' name gives its status, how many seasons and episodes you have, and its TMDB and TVDB IDs. The name before each ID is a link to the series' page on that site, and pointing at an ID shows the button that copies it.

A series that sets no order of its own in Plex follows its library's default, and the Plex icon in *Used By* stands on that order's row. A Plex library of shows offers two orders, *The Movie Database* and *Alternate*, and a series on its library's default in an Alternate library follows TVDB's aired order, so *Export Table as CSV* names that order "the library's default, Alternate, which is TVDB Aired". Plex follows exactly the order its library names, and does not choose an order by your files. Tabularr reads each library's default order when it reads every library of your Plex server, such as in *Get Latest from Plex*, and when it reads a series for [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers). A first scan and a scan of selected folders read the order of each library of shows they reach whose order Tabularr doesn't know yet, so the table marks it right after the first scan. Until a read has stored it, the file says "the library's default order".

Each row has a table of the episodes in each season, with a column for each season and *Specials* first. Its rows are *On Disk*, which counts your files, then each TMDB order Tabularr has counted, then each TVDB order that a scan or *Fetch Other Orders* stored, each named with TVDB before its name, such as *TVDB Aired* or TVDB DVD. On a series' card, a name that starts with TMDB has TMDB's small square logo before it, and one that starts with TVDB has TVDB's, so you can tell the two providers' orders apart at a glance. A scan fetches every order TMDB and TVDB offer for each series it finds, and leaves out the *Aired* order of a series whose files fit it, which the card still lists from the provider's episodes Tabularr holds. The order of either provider with the most files at the same episode number says *Closest* beside its name. A series with more seasons than fit across the page scrolls sideways inside its table, and the names of the rows stay in place.

*Compare* above the list chooses what the tables mark. Its first menu is the baseline each table is compared against, and its second is the order compared with it. Each menu offers *On Disk*, *TVDB Aired*, *TMDB Aired*, and *Closest TMDB Order*, which is the TMDB order with the most files at the same episode number in each series, whichever order the table marks *Closest*. Both menus start on *Choose an Order*, and the tables mark nothing until you choose in both. Then a line under each menu says how its choice shows in the tables: the first menu's row is tagged *Baseline*, and the second menu's row is tagged *Compared*, with its seasons that differ from the baseline in blue. The button between the menus swaps the two once both are chosen. The pair applies to every table on the page at once and is remembered in your browser for the next visit. The toolbar that holds *Compare* stays pinned under the top bar while you scroll down the list, so you can change the comparison from anywhere on the page.

The marks above each table count the seasons that differ, such as “2 of 40 seasons differ,” and say *The specials differ* when the specials do. A mark beside them says which seasons hold your files. When one of the two choices is *On Disk*, a season is marked only where it holds more files than the order lists, because a file you don't have is no difference in the order, and the marks say which seasons hold more files than the order lists. Specials are left out of how many episodes are at the same episode number.

*Used By* says which app uses which order. Each app that numbers or shows the series has its icon on the row of the order it uses: Tabularr on the order it numbers the series by, of TMDB or TVDB, Sonarr on TVDB's order it numbers your files in, and each Plex, Jellyfin, and Emby server on the order it shows the series in. A Jellyfin or Emby server shows a series in an order of the provider it reads the series' episodes from, so its icon stands on that provider's row of the kind it shows, such as *TVDB Aired* for a server that reads the episodes from TVDB, and pointing at it names that provider. The icons on a row stand side by side in the middle of the column, Tabularr first, then Sonarr, then the media servers by their names, so the icons of apps that use the same order stand together in one row, and a row whose order no app uses is empty. Pointing at an icon names Tabularr, Sonarr, or the server and says why it uses that order.

Each icon is also a link to the series in that app, and pointing at it says where a click goes, such as "Click to open this series in Sonarr." Sonarr's icon opens the series' page in Sonarr, and the icon of a Plex, Jellyfin, or Emby server opens that server's page of the series, each in a new tab, built from the web address of its connection in {page:Settings.Connections} as the *Open in* buttons of {page:ReviewMatches} are. Tabularr's icon opens the series' page in Tabularr, in place of the page you are on, and on the series' own *Order* tab it opens nothing. An icon whose app has no web address, or no page of the series that Tabularr knows, is an icon only. The Tab key reaches each link, and Enter opens it.

Tabularr's icon stands on the order Tabularr numbers the series by, which is one of these:

- The order you chose in [Metadata Choices](metadata-choices.md) or with *Set in Tabularr*, of TMDB or of TVDB.
- TVDB's order of the kind that the series type in Sonarr names, when the order comes from Sonarr, because Sonarr numbers your files in TVDB's order.
- TVDB's order when TMDB has no episodes of the series.
- TMDB's order otherwise.

Pointing at Tabularr's icon also says where its order came from, in parentheses. Sonarr, a media server such as Plex, and an NFO file say only which kind of order your files are numbered in, such as aired, and Tabularr picks the order of that kind, TVDB's for Sonarr and TMDB's for the others, so the tooltip says "matches" before the source, as in "Tabularr numbers this series by TVDB Aired (matches Sonarr)". When a media server names the TMDB order itself, such as an episode group the series is set to in Plex, the tooltip says "from" before it, as in "(from Plex)". It says "(the library's default)" when the order is the one chosen for the series' library, "(your choice)" when you chose it with *Set in Tabularr*, and "(the default)" when nothing named an order, so Tabularr uses the aired order.

Sonarr, a media server, an NFO file, and the library's default never move a series to an order that has none of your files at their own episode numbers. When the order one of them names has none, Tabularr takes the order the next of them names, and the aired order when none is left. A series you set to TVDB's Absolute order in Plex, while your files are named by season and episode, such as `S01E01`, is not numbered by an absolute order in Tabularr, because an absolute order places a file by the absolute number in its name. The order you choose with *Set in Tabularr* is always yours, whether or not your files fit it.

An app whose order has no row in the table, such as a Jellyfin server set to a *Story Arc* order or a Plex server whose library's default order Tabularr has not read yet, has no icon in the table. A line under the table names it with its icon and says which order it uses, and clicking the icon opens the series in that app, as an icon in *Used By* does.

When you choose *Set in Tabularr* or *Set in Plex*, the icons follow your choice at once. Until Tabularr has fetched the episodes in the order you set, a turning spinner stands in place of Tabularr's icon on that order's row. Until Plex has been set to the order, a spinner stands in place of the Plex icon on that order's row. Pointing at the spinner says what it waits for. When the fetch or the change in Plex has finished, the card is drawn again by itself in its place and the spinner turns into Tabularr's or Plex's icon. If the fetch or the change in Plex failed, a red warning mark stands in its place, and pointing at it says why. *Undo* shows the spinner the same way on the order it goes back to.

Beside the seasons, *Matches on Disk* says how many of your files each order, *TVDB Aired* included, has at the same season and episode number as the file on disk, such as "89 of 89", and pointing at the heading says so. Every order is counted against the same files, so the *On Disk* row's cell in that column says how many files there are, such as "89 files". The *On Disk* row is the only bold row of the table, because every order is compared with it. *In Plex*, which shows only for a series a Plex server holds, says whether Plex offers the order for the series. When two Plex servers hold the series, each has a column of its own, headed *In* and the server's name, because each server lists its own orders. After the Plex columns, each Jellyfin or Emby server that holds the series has a column of its own, *In Jellyfin* or *In Emby*, that says *Offered* or *Not offered* for the orders it lists under "Display order". Pointing at the heading of such a column names the server. A server's column shows once a sync of its connection has read the orders it offers for the series:

| *In Plex* says | Which means |
|---|---|
| *Offered* | Plex offers the order for the series. |
| *Not offered* | Plex doesn't list the order for the series. |
| *Not updated* | Plex still offers one of TVDB's orders for the series, and you can set the series to it in Plex or with *Set in Plex*, but Plex no longer gets new data from TVDB, as [Plex after TVDB](/guides/connections/plex-after-thetvdb) explains. |

Plex lists TVDB's orders under names such as `Deprecated - TheTVDB (Aired)`, or `TheTVDB (Aired)` for a series Plex shows in TMDB's order, and Tabularr shows them by those names in [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers). Pointing at a *Not updated* cell says since when and why: episodes added and changes made at TVDB after that day do not reach Plex in that order. Whether Tabularr can set such an order comes only from the orders Plex lists for the series when Tabularr reads it, so once Plex no longer lists an order, or lists it under another name, the cell says *Not offered* and Tabularr does not set it.

On the row of the order a media server shows the series in, that server's own column says what it shows instead of whether it offers the order:

| The server's cell says | Which means |
|---|---|
| A count, such as "20 wrong", "1 missing", and "30 not known" | The server shows 20 files as the wrong episode. 1 file is missing, because the server shows it as no episode or holds no episode of it, such as a file Plex keeps as a local item after it loses the file's match. Tabularr cannot tell which episode the server shows for 30 files, which [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers) marks *Not known*. Each count stands on a line of its own, and the cell is orange. On a card, the cell opens [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers) for that server over the page, on the order the server shows the series in now, with those files marked, and pointing at the cell says so. |
| *All correct* | The server shows every file on disk as the right episode. |
| *Not read yet* | Tabularr has not read which episode the server shows for the series' files, neither in a sync of the server nor when [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers) read the series. |

The counts come from the newest read of the series on the server: the last sync of the server, or the read *Set Episode Order in Media Servers* made when you opened it, which it keeps, when no sync changed one of the series' episodes there since. The card asks the server nothing, and the server's panel under the table counts from the same read, so the two always agree.

The other cells of the column still say *Offered* or *Not offered*. A server whose order has no row in the table has no such cell, so the blue note on the card says how many files it shows as the wrong episode.

The table says how many of your episodes each order has at the same episode number and, in a column for each Plex, Jellyfin, or Emby server that holds the series, whether that server offers the order. The *Newest Episode at Same Number* condition in the [filter builder](filters.md) finds the series whose newest episode has another number in the order Tabularr uses, and if the newest episode of a series that still airs does, the next one will too.

Plex offers only some of TMDB's orders, and lists them once it has refreshed the series. *In Plex* says *Not offered* when Plex doesn't list an order: Plex can't be set to that order, but *Set in Tabularr* in the order's Tabularr panel still makes Tabularr number the series by it, so your files take their episode titles and dates from it.

When several orders hold as many of your files, *Closest* marks first the one that Tabularr or the media manager, such as Sonarr, already uses, then one that every media server holding the series can show. A Plex server counts only when it holds the series, and Jellyfin and Emby can show an aired, DVD, or absolute order of the provider they read the series' episodes from.

### What an order would do

A card opens with no order chosen. Above the first card, a tip says to click an order's name to see what it would do, and names the places the panels of the cards on the page stand for: Tabularr, each kind of media server that holds one of the series, your files, and the providers of the orders, such as "Click an order's name on a card to see what it would do in Tabularr, Jellyfin, your files, and TMDB." for a page of series that only Jellyfin holds. The X at its end hides the tip for good. A blue note under the series' title says only what the table can't show: that no order has every file at its number, with the closest order and how many of the files it has at another number, why an order could not be fetched, and how many files a media server shows as the wrong episode when the order that server uses has no row in the table, such as "Living Room shows 8 files as the wrong episode." That last line opens [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers) for that server, as the server's cell does. A card with none of these has no note.

Click an order's name in the table, and its row takes a colored highlight and the card shows what that order would do in each place it reaches, a panel for each, under a heading that names the order, such as "What TMDB Seasons Would Do". Click the name again to close the panels, or click another order's name to move them to that order. The card stays open on its order after anything you do in a panel, such as *Set in Tabularr* or *Undo*, and when a task it waits for ends, and it stays in its place on the page with the cards around it. The next time you open the list, every card opens with no order chosen again, and a series that now belongs to another group is listed there.

Each panel says one of these things about the order: *Done*, a button that does it, *Not needed* with the reason, *Not possible* with the reason, or, for a media server, *Not read yet*, *Change in Jellyfin*, *Change in Emby*, or *Refresh in Plex* with what to change in the server. The first line of a panel names the place with its icon, and holds the state or the button at its right, and the sentences that say why stand under that line. *Done* is green with a check, *Not needed* and *Not read yet* are gray, *Not possible* and *Change in Jellyfin* are blue, and none of them is a button. A panel with a button says in one sentence what pressing it would do. Every panel is about the order you clicked alone: no panel names another order or offers a button for one, and no panel repeats a count the table shows. The panels stand in this order, with the media servers together:

| Panel | What it says |
|---|---|
| *Tabularr* | *Done* when Tabularr numbers the series by the order. Otherwise *Set in Tabularr* makes Tabularr number the series by it, for an order of TMDB or of TVDB alike. The panel says *Working* while Tabularr fetches the episodes in the order |
| Each Plex server | *Done* when Plex shows the series in the order and shows every file as the right episode. When Plex shows the series in the order but does not show every file right, the panel is never *Done* and shows no count, because the server's cell in the table counts those files: it says "Plex shows this series in this order.", and *Set in Plex…* opens [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers) on the order Plex shows now, with those files marked, as the cell does. The *.plexmatch Files* panel offers the hints that give Plex the right episode of those files. Where Tabularr has not read which episode Plex shows for each file, the panel says *Not read yet* and "Plex shows this series in this order. Tabularr has not read which episode it shows for each file yet.", as the cell does. Otherwise *Set in Plex…* opens [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers) with the order chosen, so you see what every episode becomes before Plex changes, and the panel says which files Plex would show as the right episode, such as "Plex would show each file that matches this order as the right episode.", without the count the table shows. Once *Set in Plex…* has read Plex's own list of the order, the panel counts the files from that list instead, because Plex keeps each file at the episode that list gives it after the order is set, and the dialog names each file the list gives another episode or none. Until then the panel says that Tabularr has not read the list yet, because opening a card asks Plex nothing. When Plex would show fewer files right than it shows now, an orange line above the button says so. When a .plexmatch file Tabularr wrote gives the files their episodes in another order, the orange line also says that *Set in Plex…* empties that file. Tabularr then has Plex scan the series' folder again, because Plex keeps the episodes the file gave after the order changes. Where Plex has not listed TMDB's orders for the series yet, *Refresh in Plex* asks Plex to refresh the series, and the next sync reads the orders Plex lists. Where Tabularr has no connection to ask that Plex server with, the panel says *Refresh in Plex* in blue, and to choose *Refresh Metadata* from the series' menu in Plex. When Plex shows the series in one of TVDB's orders, the panel of that order adds since when Plex has gotten no new data from TVDB, so episodes added and changes made at TVDB after that day do not reach Plex in that order. The panels of the other orders say nothing of it, because it is about the order Plex uses. When Plex does not list the order for the series, the panel says "Plex does not list this order for this series." Plex still lists TVDB's orders, so a TVDB order Plex lists gets *Set in Plex…* as a TMDB order does, and for a series that has not ended, an orange line above the button says what it costs: Plex gets no new data from TVDB, so new episodes and changes at TVDB do not reach Plex in that order |
| Each Jellyfin or Emby server | *Done* when the server shows the series in the order and shows every file right. Otherwise the panel of that order shows no count, because the server's cell in the table counts the files, and says that the server shows the series in this order, with *Set in Jellyfin…* or *Set in Emby…* on the order it shows now, or *Not read yet*, as Plex's does. For another order, *Set in Jellyfin…* or *Set in Emby…* opens [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers) on that server with the order chosen, where the server lists the order under "Display order", and the panel says which files the server would show as the right episode, without the count the table shows, and counts them from its own list of the order once Tabularr has read it. On Emby, the panel warns before *Absolute* on a series whose files carry more than one season, because Emby keeps watched marks on the episode number and hides some of those files as duplicates. *Not possible* says why for an order the server does not list, and for one of TMDB's episode groups that Tabularr cannot set there: Jellyfin's *DVD* and *Absolute* show TMDB's group of that type, so Tabularr sets such a group only when TMDB has one group of its kind for the series, and which group Emby shows is not known. When the server reads the series' episodes from the other provider, such as TVDB for a TMDB order, its display orders are that provider's, so the panel says *Change in Jellyfin* or *Change in Emby*, and to put that order's provider first among the episode metadata downloaders of the series' library in the server, and to refresh the series, after which Tabularr can set the order there. The panel says the same when the server already shows the series in the display order the order needs, such as *Aired* for both TMDB's and TVDB's aired orders, because setting it again would change nothing |
| *.plexmatch Files* | Shown when a Plex server holds the series. The hints in those files tell Plex the right episode of each file, and *Write .plexmatch Files* starts [Write .plexmatch Files](/manual/metadata-tasks/write-plexmatch-files) on the series. The button is there only where that task would write a file as far as Tabularr can tell from what it holds. The task checks the series again before it writes, and when no file gets a hint after all, it writes nothing, and its row in the task monitor says why, such as "No .plexmatch file was written, because each line would give a file an episode number that another file already has". The card then shows *Write .plexmatch Files* turned off, and pointing at it gives that reason, until a sync of the Plex server changes what Plex shows of the series or you say which episode a file holds. Where the button is not there, the panel says why, such as that Tabularr has not read the order Plex shows the series in yet, so it cannot tell whether hints would help, or "Plex does not show this series in this order.", because the hints hold the numbers of the order Plex shows, which it says also of an order that has every file at its own episode number, or *Not needed* because Plex shows the series in the order, the order has every file at its own episode number, and Plex shows every file right, so Tabularr writes no .plexmatch file. Where Plex shows the series in the order and shows files wrong, the panel offers *Write .plexmatch Files*, whose hints give Plex the right episode of those files, also when Plex lists another order that has every file at its own episode number. *Remove*, beside the .plexmatch line on the series' *Order* tab, takes the files out again |
| *Files on Disk* | *Not needed* when the order has every file at its own episode number. Otherwise *Rename Files* starts {task:3b3ffe32} on the series once you confirm. It is *Not possible* while Sonarr or another media manager manages the series, because the manager would rename the files back, and until the order is set in Tabularr, because a rename gives the files the numbers of the order Tabularr uses, whether it is TMDB's or TVDB's. While Tabularr fetches the episodes in the order, the panel says that *Rename Files* is offered once Tabularr has them. Before the button, the panel names each media server that shows the series in another order and so would show fewer files as the right episode after the rename |
| *TMDB* or *TVDB* | *Not needed* when the order has every file at its own episode number. Otherwise *Open on TMDB* or *Open on TVDB* opens the order on its site, where you can correct it: the series' seasons on TMDB for TMDB's aired order, the episode group on TMDB for one of TMDB's episode groups, or the series on TVDB for a TVDB order |

A line under a button says whether its task was started.

An order whose files Tabularr has not counted yet, such as one fetched before Tabularr counted orders, says so in each panel, and the *Tabularr* panel offers *Fetch Other Orders*, which counts them. A series whose files on disk are all specials gets no count in any order, because Tabularr counts no special in an order. In both cases no panel advises a set, a rename, or a correction, because it has no count to go by.

### Files without an episode number

A series with a file whose file name has no episode number shows the file under *Files Without an Episode Number* on its card, in whichever group the series is in. Each file shows its path inside the series' folder, with the whole path in its tooltip, and the sentence "Its file name has no episode number. Rename it with its season and episode, such as S01E03." A file name with a number that names no episode, such as S08E00, is not listed, because it has a number.

### Buttons

| Action | Does |
|---|---|
| *Compare Episodes* | Opens the episodes of the order the card is open on beside your files, or of the closest order when no order is chosen |
| *Set in Tabularr* | In an order's Tabularr panel, of TMDB or of TVDB, makes Tabularr number the series by that order, the same as choosing it as the *Episode Order* in [Metadata Choices](metadata-choices.md). It takes back an order chosen for the series' other provider, makes the order's provider the series' first source, and fetches the series' episodes from that provider again in the order, so the episode titles and numbers in Tabularr follow once the fetch has finished. It changes nothing in a media server. A message in the panel says what changed, and *Undo* beside it puts back the order and the first source the series had before |
| *Set in Plex…*, *Set in Jellyfin…*, *Set in Emby…* | In an order's panel of that server, opens [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers) on the server, which shows what every episode becomes before it changes the series there |
| *TMDB* and *TVDB* | Open the series' page on that site |
| *Hide* | Takes the series out of its group until you choose *Unhide* under *Episode: Hidden* |
| *Export Table as CSV* | Saves the group as a file a spreadsheet opens, named after the group, such as `episode-no-match-wrong-order.csv` or `episode-matched.csv`. It stands beside the group's name, under *Set Episode Order…* on *Wrong Order* |

A right click on a series' heading opens these buttons in a menu at the mouse, with *Copy Folder Path* for the series' folder, as [Metadata Matches](metadata-matches.md#the-title-matching-views) describes.

A scan fetches every order TMDB and TVDB offer for each series it finds and counts your files in each. It fetches a series' orders again only on a day TMDB or TVDB lists the series as changed, so a series that is still airing follows its new episodes. *Compare Episodes* counts one series' files as they are right now. Until a series' orders are fetched, and when a provider failed to answer for one of them, its card under *Episode Matching* offers *Fetch Other Orders*, which asks TMDB and TVDB straight away. The [Fetch Other Orders](/manual/system-tasks/fetch-other-orders) task does the same for every series of the library whose orders Tabularr does not hold yet. After you update from a version whose scans fetched only the *Aired* order of most series, such as 0.1.0-beta, Tabularr runs that task once by itself in the background, so the cards stop offering *Fetch Other Orders* once it has finished.

When TMDB or TVDB fails to answer for one order, the others are kept, and the *Order* tab and the series' card under *Episode Matching* say which order failed and why. A later scan asks for that order again after 1 hour, then 4, then 16. After four failures, only *Scan & Update* and *Fetch Other Orders* ask again, and that button asks straight away.

## On the Order tab

A series' *Order* tab in [the media panel](the-detail-panel.md#episode-order) shows where the series stands and changes nothing. You choose, set, and compare an order on the series' card under *Episode Matching* in {page:ReviewMatches}.

A line at the top names the view of {page:ReviewMatches} that lists the series, such as *Episode: No Match*, which is the term over its card with its area's short name. When that term leaves something unsaid, such as the order that matches every file or that the last fetch from TMDB failed, a note beside it says so, as the first fact on its card does. When the series waits under *Episode: No Match*, or a media server shows some of its files as the wrong episode, a button beside that line opens the page of {page:ReviewMatches} that lists the series, on the half that lists it, with the series' TMDB ID in the search field, or its TVDB ID when it has no TMDB match. The button is named for the page it opens: *Open Episode: No Match* while the order Tabularr numbers the series by doesn't have every file at the same episode number, and *Open Media Server: No Match* otherwise.

Below the line is the series' [season table](#the-season-table), the same table as on its card, with the *On Disk* row, each order with how many of your files it has at the same episode number, *Used By*, *In Plex* and the column of each Jellyfin or Emby server, and *Closest*. While Tabularr fetches the episodes in an order you set, or Plex is being set to one, the tab shows the spinner in place of Tabularr's or Plex's icon and draws itself again when the work has finished. The names of its orders are plain text rather than buttons. When no order has been compared with the files of the series yet, a sentence says so in place of the table. A series no Plex server holds has no *In Plex* column, and *Used By* says which order each media server that holds it shows. A movie has no *Order* tab.

If [Write .plexmatch Files](/manual/metadata-tasks/write-plexmatch-files) wrote a file for the series, a line above the table says for how many files it gives Plex the number. *Show Files* lists them, and *Remove* deletes the .plexmatch file. When a video file is new or was renamed by something else, the line under it says so, and *Write Again* adds it to the .plexmatch file.

### The next episode

A line on the series' card under *Episode Matching*, and on its *Order* tab above the table, warns when the next episode of a series that still airs has a different number in TMDB's order than the one your next file will get, or isn't in the order at all. Plex would show that file as the wrong episode, or as none. The warning appears 30 days before the episode airs, and writes the day in the form {setting:general.date_format} sets. *Hide for This Series*, beside the warning on the card, turns the warning off for the series in both places.

The number is Sonarr's. For a series Sonarr doesn't have, it is TVDB's if TVDB's order has your files at the same episode number, or else TMDB's, if your newest file is at TMDB's own number. Tabularr doesn't send a notification about it. To find these series, use the *Next Episode* and *Next Episode at Same Number* [columns](columns.md) and the filter of the same name.

## Compare the episodes

The list shows each file's episode on the left and the order's episode on the right, with how sure the match is and what it is based on. The left side names each file by the episode Sonarr gives it, and by the episode title in the file's name where that title names another episode, as "Panic at Malibu Pier" does for the first file of Baywatch's season 1. A file Sonarr has no record of goes by the episode title in its name too, and by its whole file name when the name holds no title. The buttons above it narrow the list to the episodes with a different number, to those that need a review, or to those the order doesn't list.

The line above the list says how many of your files the order has at the same episode number, the same count as the series' card, then how many are at another number and how many of those are specials, and then how many are still to review, such as "20 of 22 at the same episode number, 2 at another number, 1 of them a special, 1 to review". A file to review at its own number counts as at the same episode number, and the *Needs Review* button lists it.

Each order in the box that picks the order carries the icons of the apps that use it, the same icons as in the *Used By* column of the series' card: Tabularr's when Tabularr numbers the series by it, and the icon of each media manager and media server that shows the series in it. The icons stand at the end of each order's row when the list is open, so you see which order each app uses before you choose, and the order you compare shows its icons at the right end of the box. Pointing at an icon says why that app uses the order, such as "Plex shows this series in TVDB Aired, its library's default, because the series sets no order of its own." An order no app uses has no icons.

The buttons at the bottom act on the order you compare:

| Button | What it does |
|---|---|
| *Close* | Closes the list |
| *Set in Tabularr* | Numbers the series by the order in Tabularr, as on the series' card. A message beside the buttons says what changed, and *Undo* takes the button's place. While Tabularr numbers the series by the order already, the button is grayed out, and pointing at it says so |
| *Set in Plex…*, *Set in Jellyfin…*, or *Set in Emby…* | One button for each media server that holds the series, the same buttons the series' card offers in its media server panels. Each opens [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers) on that server with the order chosen, so you see what every episode becomes before the server changes, and its *Back* returns to this list. A server whose connection you have not added, or have turned off, has no button |

Each server's button takes the state its panel on the series' card has, and pointing at the button says why it is in that state. The button is grayed out and pressed while the server shows the series in the order already, and pointing at it says so with the server's name, such as "Jellyfin shows this series in TMDB DVD already." While Tabularr sets the order on the server, the button is grayed out with a spinner. When the server cannot be set to the order, such as one it does not list for the series, the button is grayed out, and pointing at it gives the card's reason, such as "Jellyfin does not list this order under Display order for this series." The message beside the buttons says only what the icons and the buttons cannot: the card's warning before a set that is ready, such as "Plex would show fewer files as the right episode in this order than it shows now.", and, in red, why the last set failed, while the button stays ready to try again. Opening the list asks no media server anything, so these states are what Tabularr read from each server in its last sync or set.

*Set Episode Order in Media Servers* counts something else: how the media server shows each file in the order, judged by the episode your media manager, such as Sonarr, says the file holds. This list judges by the episode Tabularr matched to the file. So a file that Tabularr matched to a special, while Sonarr names a regular episode, has a different episode number here and stays right in *Set Episode Order in Media Servers*.

![Compare Episodes for Batman: The Brave and the Bold, which TMDB Aired has at the same episode numbers but for three files](shot:compare-episodes "Each file beside its episode in TMDB Aired. The three files at the end of the second season have a different episode number in TMDB Aired, which the State column marks, and the files around them are at the same episode numbers.")

A file whose match isn't sure has a list. Choose the episode that is in the file, or *No Episode* when the provider doesn't have it. A match marked *Sure* can be wrong too, and *Change* beside it opens the same list.

The list offers every episode of the order. The ones under Held by Another File name the file that has each one now. If you choose one of those, the other file is matched again, so to swap two files, choose the right episode for both.

A file can hold more than one episode, such as a file named S01E01-E02 for a double episode. Choose its first episode in its list, and then choose *Add an Episode* under the list. A second list opens, where you choose the next episode the file holds. Do this for each of its episodes. The file then gets the names of all of its episodes, and each of them is kept as your choice. To take one episode out again, choose *Remove This Episode* in its list. If TMDB or TVDB stops listing one of the episodes, its list says *Not in This Order*, and the choice stays, so the episode comes back by itself when the provider lists it again.

Your choice survives every later scan, gives the file that episode's name and date, and shows as *Yours*. *Automatic* takes one choice back, and *Clear My Choices* takes back all of them for the series. If a choice can't be kept, a line at the top of the list says why, and nothing changes.

A choice belongs to the episode number, such as S02E05, and not to the file, as Sonarr keeps a file's episode by its number. If Sonarr or another program renames files to other numbers, a file that moved to another number loses its choice, and the file that now has the old number gets it. After renumbering a series outside Tabularr, choose *Clear My Choices* and choose again where a match is still wrong.

When the series is matched to a different TMDB or TVDB series, its choices are cleared by themselves, because they name episodes of the series it was matched to before.

The count in the order list above the episodes counts a match that still needs a review under *Needs Review*, even when the file is at its own number, so a line that says all 12 are at the same episode number means none of them needs one.

TVDB marks a few series whose episode order it does not trust as randomized. Every match of such a series on TVDB's aired order needs a review, and its row under *Episode Matching* in {page:ReviewMatches} says that TVDB marks the order as randomized, so you know why its episodes wait for you.

## Media Server Matching

After each sync, every episode a media server shows is checked against the episode in the file. A file counts when the server shows it as a different episode, or hasn't matched it to any episode while Tabularr knows which one it is.

{page:ReviewMatches} lists the series of these files under *Media Server Matching*, on one page, *Media Server: No Match*, which shows each series as its card from *Episode Matching*, because fixing a media server means finding the order it should show the series in. Each media server is judged on its own, Plex, Jellyfin, and Emby alike, whatever order Tabularr numbers the series by, so a series can be *Episode: Matched* and still be listed here. A switch at the top of the page moves between its two halves, and each half shows how many series it has.

| Half | What it means for you |
|---|---|
| *Wrong Order* | A media server shows the series in an order that doesn't have every file at the same episode number, and the server offers another order that does. Click that order's name on the series' card, and *Set in Plex…*, *Set in Jellyfin…*, or *Set in Emby…* in that server's panel sets it on that server |
| *No Perfect Match* | The order the media server shows already has every file at the same episode number, no order the server offers has every file, or the server shows only specials as the wrong episode. Click the count of wrong files to see each file, and correct the match on the server itself |

The count of wrong files in a server's column of the card's season table, such as "20 wrong", opens *Set Episode Order* on that server with those files marked, which is where you see each file the server shows wrong. A file counts as *Shows Another Episode* only when the server's ID, name, and date all disagree with a sure match, so an episode that only has a different name or date doesn't count. The file stops counting by itself once the server shows the right episode. A special counts only while {setting:episode_guard.specials} is on, on {page:Settings.Metadata}, and only when Tabularr is sure which special the file holds.

*Open Media Server: No Match* on a series' *Order* tab opens the page on the half that lists the series, with the series' TMDB ID in the search field. The search field above the list keeps the series whose series title, year, or folder name holds the text you type, or whose TMDB, TVDB, or IMDb ID it is, as [Metadata Matches](metadata-matches.md#search) explains. Clear the search field to see every series again.

A media server that is turned off is left out of the page, its counts, and notifications. When you turn it back on, its files count after the next sync or scan reads it, and a file you were already told about isn't announced again.

| Action | Does |
|---|---|
| *Hide*, on a series' card | Hides every file of the series that a media server shows as the wrong episode, while the server keeps showing it wrong in the same way, and takes the series off the page. Each file is listed under *Files* on *Hidden*, the link at the end of the *Matches* list, where *Unhide* counts it here again. A file comes back by itself if the server corrects it and then shows it wrong again, or when *Shows Another Episode* becomes *Not Matched* or the other way round |
| *Export Table as CSV* | Saves each file that a media server shows wrong in the series of the half you are on, which the search keeps, as a file a spreadsheet opens, such as `media-server-no-match-wrong-order.csv`. Its *Group* column names the half, *It Dates It* gives the day the server dates the episode as `YYYY-MM-DD`, and *Since* gives the date and time Tabularr found the file shown wrong, with the offset of the time zone set in {setting:general.timezone}. It stands beside the page's name |

Under *Files* on *Hidden*, the files are grouped under their series. Each series starts with a heading row that names it, links to its title page, and says how many of its files are hidden. Under it, each file is one row. *Episode* gives the episode's season and number, such as S01E02. *On Disk* names the episode the file holds, as Tabularr matched it on TMDB or TVDB, over the file name. *The Media Server Shows* gives the server's logo and the episode the server shows, or “No episode” when the server has not matched the file. Pointing at it says which server shows it and when Tabularr found the file shown so. *Open* opens the episode in the media server, and *Unhide* counts the file again.

{setting:episode_guard.another_episode} and {setting:episode_guard.not_matched} on {page:Settings.Metadata}, and on the Features step of {page:Setup}, turn each kind off, on the page, on the *Order* tab, and in notifications. A [notification target](/manual/settings/notifications) with the *Media Server Shows the Wrong Episode* event gets one message per sync. If Tabularr stops before sending it, the next scan or sync sends it.

In the [filter builder](filters.md), *Episode Match* under Plex, Jellyfin, and Emby *Episode / Track*, with the value *Shows Another Episode* or *Not Matched*, finds these files in the table, and *Newest Episode at Same Number* under each provider's title source finds the series whose next episode won't match.
