---
title: Plex after TVDB
description: Since December 3, 2026, Plex gets no new data from TVDB. Find out which of your shows that touches, what each way forward costs, and how to try one before you change your library.
order: 6
covers:
  - src/Connections/Plex/Support/PlexItemMapper.php
---

What Plex already has stays: your libraries, your settings, and the names, summaries, and pictures of the episodes you own. The change is about what comes after, which is new seasons and new episodes. This page says only what Plex or its staff have said about the time since December 3.

## Who is affected

Only TV shows are affected, and movies are not. A show is affected in either of two cases:

- Plex numbers it in one of TVDB's orders.
- It is in a library on Plex's old TVDB agent.

TVDB and TMDB often count the same show differently. One has three seasons of 12 episodes where the other has one season of 36. Plex finds an episode by the season and episode number in its file name, so the number has to be right in the order Plex uses. Sonarr names files in TVDB's order.

To see which order a show has, look in two places.

1. Open the library's menu in Plex, choose *Manage Library*, then *Edit Library*, and look at Episode ordering under *Advanced*. It says "The Movie Database", which is TMDB, or "Alternate", which is TVDB's aired order. Plex 1.43.6 calls TVDB's order "Alternate" since it stopped getting data from TVDB, and an older Plex calls it `TheTVDB`. A new library starts on "The Movie Database".
2. Edit a show and look at Episode ordering under *Advanced* there. Library default means it follows the library's order exactly: Plex does not look for an order that has your files at their numbers, so a file numbered the other way stays unmatched. Anything else is the show's own order, which wins.

| You see | What it means |
|---|---|
| The library is on "Alternate" or `TheTVDB` and the show on Library default | The show is affected |
| The show has an order that starts with `Deprecated - TheTVDB` or `TheTVDB` | The show is affected, whatever the library says |
| Both are on "The Movie Database", and your files come from Sonarr | Nothing changed on December 3. Some episodes may already be wrong, so look at the next two rows |
| An episode is called Episode 5, with no summary | Plex has no episode with that number in the order it uses |
| An episode has the name and summary of another one | The number exists in both orders and belongs to another episode. Plex shows no warning |

If you use Tabularr with a TMDB connection, *Episode Matching* on {page:ReviewMatches} compares your files with TMDB's orders for every series, and says how many files of each series every order has at the same episode number. [Episode orders](/manual/media-table/episode-orders) explains it.

### Find the episodes Plex could not match

Plex can list them for you. A TV library offers a filter called Unmatched for its episodes, and another of the same name for its shows. The filter for episodes lists exactly the episodes that Plex could not match, the ones called Episode 5 with no summary. It does not list an episode that shows the name of another one, because Plex counts that episode as matched, so compare those with your files yourself.

Plex offers the filter while the library lists episodes, so set the library to list episodes rather than shows before you look for it among the filters.

### The old TVDB agent

Some libraries still use an older agent of Plex's that takes its data from TVDB, which Plex calls "the legacy TheTVDB metadata agent".

<!-- fold What is an agent? -->

An agent is the part of Plex that looks up what a video is and fetches its summary, its cast, and its pictures. Each library has one. New TV libraries use the one called *Plex Series*, and a library that was made with an older one keeps it until you change it.

<!-- /fold -->

To see which one a library has, open *Edit Library* as above and look at *Agent* under *Advanced*, as [Plex's page on agents](https://support.plex.tv/articles/200241558-agents/) shows. *Plex Series* is the current one. The rest of this part is for a library whose *Agent* is the old TVDB agent.

Plex says in [its announcement](https://forums.plex.tv/t/upcoming-change-thetvdb-metadata-support-ending-on-december-3rd/946215) and on its support pages what happens to such a library:

- The old agent no longer works since December 3.
- What Plex already has for your shows does not change.
- New shows and new episodes are not matched. To match is to find out which show and episode a file is.

Plex encourages you to move such a library to a newer agent, as [Plex's support page](https://support.plex.tv/articles/migrating-a-tv-library-to-use-the-new-plex-tv-series-agent-scanner/) explains. The first step below is this page's advice, and the other two are what Plex Web offers for a library on an old agent.

1. [Back up Plex's database](#back-up-plexs-database-first).
2. Open the library's menu and choose Library Upgrade Required, which Plex Web shows only for a library on an old agent. A dialog of the same name opens.
3. Leave the dialog's box for a refresh after the upgrade checked, and choose Upgrade. Plex moves the library to *Plex Series* and then refreshes all of its metadata, which is what changes your shows. With the box cleared, your shows stay as they are until you choose *Refresh All Metadata* in the library's menu. If Plex runs more than one library on an old agent, the dialog also offers Upgrade all libraries.

A library that moves from the old agent to *Plex Series* keeps every show as it was until the refresh, which then gives each episode its name and summary from *Plex Series*.

What Plex shows for them can look different afterward. Fields you locked stay, and {task:20c92dd9} locks the titles and summaries of whole series. *Plex Series* [counts episodes in TMDB's order](https://support.plex.tv/articles/naming-and-organizing-your-tv-show-files/) unless you choose another one, so read the rest of this page before you refresh. The choices below are for a library on *Plex Series*.

Plex says that you can go back to the old agent at any time, and that the library then needs another refresh. A library that goes back to the old agent keeps the names and summaries that *Plex Series* gave it. Since Plex 1.43.0, Plex Web offers the old agents only when Show legacy agents during library setup is on, which is an advanced setting in the server's *Library* settings.

For the newer agents, a Plex developer [answered on Plex's forum](https://forums.plex.tv/t/tvdb-metadata-being-removed-issues/946220/53) that the TVDB data a show already has does not go away. The developer also wrote that the order TVDB (DVD order) would be called something like Alternate (DVD order), and a new episode of a show that is still on a TVDB order gets the data of the TMDB episode with the same season and episode number.

## The choices

| Choice | What it costs |
|---|---|
| Leave it alone | Nothing now. A Plex employee [wrote on its forum](https://forums.plex.tv/t/tvdb-metadata-being-removed-issues/946220/53) that, as far as they know, new episodes get TMDB's data for the same number. That data is wrong where the two count differently |
| TMDB's order | Files named in TVDB's numbers show another episode or none wherever the two differ |
| A TMDB episode group for one show | A metadata refresh, a check, and only the groups Plex lists. The files have to be numbered the way the group is |
| A `.plexmatch` file for one show | A small text file in the show's folder, and the posters you chose for episodes that move |
| NFO files from Sonarr | A file beside every video, a library on another agent, and some things Plex fills in by itself today |
| Tabularr as a second provider | A library on the agent *Tabularr Metadata Provider (TV Shows)*, which keeps *Plex Series* as its primary provider, and your own TVDB API key. It fills in only the episodes Plex leaves empty |

{task:79e7bc1a} in Tabularr helps with the second and the third choice, for one show or for hundreds:

- It sets TMDB's order or an episode group on the shows you choose.
- It sets any of TVDB's orders Plex still lists, and pins shows to TVDB's order.
- It shows what every episode becomes before it changes anything.
- It puts back the watched marks that a change moves.

You can choose for each show, apart from NFO files and Tabularr as a second provider, which go for a whole library. An ended show rarely needs more than the first choice.

## Back up Plex's database first

Do this before you change anything. A copy is the one way back that also undoes watched marks that ran together, which the later sections explain.

<!-- fold What is Plex's database? -->

The database is where Plex keeps what it knows: which episodes you own, which you have watched, which poster you chose. Your videos are not in it. It is a folder of files on the computer Plex runs on, and Plex writes to it all the time.

<!-- /fold -->

1. Stop Plex.
2. Copy the folder `Plug-in Support/Databases` to another disk. It sits inside the folder `Plex Media Server`, which is in Plex's data folder. In a Docker container that is `/config/Library/Application Support/Plex Media Server`, and `/config` is the folder you mapped to it. It holds two files that belong together, `com.plexapp.plugins.library.db` and `com.plexapp.plugins.library.blobs.db`.
3. Start Plex again.

To go back, stop Plex, replace the folder with your copy, and start Plex. Everything returns to the moment of the copy, so whatever you watched since is lost. The agent a library uses comes back as well.

<!-- fold Why does Plex have to be stopped? -->

Plex changes the two files while it runs. A copy taken in the middle of that can hold one half of a change and not the other.

<!-- /fold -->

## Leave it alone

Do nothing for a show that has ended, or whose numbers are the same on TMDB. What Plex has stays.

Plex still lists TVDB's orders for a show, under names such as `Deprecated - TheTVDB (Aired)`, `Deprecated - TheTVDB (DVD)`, and `Deprecated - TheTVDB (Absolute)`, which Plex writes without `Deprecated -` for a show it shows in TMDB's order, and you can still set a show to one of them in Plex or with Tabularr. Whatever Plex calls them, Plex gets no new data for them: episodes added and changes made at TVDB after December 3, 2026 do not reach Plex in those orders. So in one of them a show that has ended keeps the episodes Plex holds already, and a show that is still running gets no new ones.

For a show that is still running and that Plex numbers in TVDB's order, come back when a new season starts. Check that its episodes have the right names. If they do not, choose one of the next three.

A show that has ended can still get something new years later: a movie, a special, or a whole new season. Plex looks up that new file in TMDB's numbers, like any new episode, so check its name when it arrives, even for a show you left alone. A movie needs a place of its own, which [A movie kept as a special](#a-movie-kept-as-a-special) explains.

## Use TMDB's order

This suits a show whose numbers are the same on both sites, or whose files you name by TMDB.

1. Edit the show, choose *Advanced*, and set Episode ordering to "The Movie Database (Aired)". For a whole library, set it in *Edit Library* instead.
2. For one show, wait a few seconds, because Plex refreshes the show by itself.
3. For a library, choose *Refresh All Metadata* from the library's menu. A changed library default does nothing until then, and a scan does not do it.
4. Compare the episode titles with your files.

Plex's scheduled task Refresh Metadata Periodically, on the *Scheduled Tasks* page of the server's settings, does not change the order for you. Plex's log says that it refreshes only the seasons that hold an episode released in the past week, so a show with no new episode keeps its old order. A refresh of one season keeps the old order as well, and only a refresh of the whole show changes it. So after you change the library's default, a show stays in the old order until you refresh the show or the whole library.

A show with an order of its own keeps it when the library's default changes and when the library is refreshed. Choose Library default on it to make it follow.

### Two files that TMDB counts as one episode

TVDB sometimes counts a long finale as two episodes where TMDB counts it as one. Sonarr names the two files in TVDB's numbers, such as S10E17 and S10E18, so under TMDB's order the first file shows the finale and the second is called Episode 18.

Plex can keep one episode in two files. Give both files TMDB's number for the episode, and put `pt1` behind the first and `pt2` behind the second, as [Plex's naming page](https://support.plex.tv/articles/naming-and-organizing-your-tv-show-files/) shows:

```text
Show (1994) - S10E17 - pt1.mkv
Show (1994) - S10E17 - pt2.mkv
```

Then choose Scan Library Files from the library's menu. A finale named this way becomes one episode with TMDB's name, and its two files become the two parts of that episode.

A `.plexmatch` file does not do the same. A line for each of the two files that names the same TMDB episode gives one episode in two versions, the way Plex shows an HD and a 4K copy of one episode, and Plex plays one version, not both one after the other.

Sonarr still counts the two files as two episodes, so it may give them their old names again when it renames the show.

Tabularr as a second provider leaves both files as they are, and gives the second one its name from TVDB, as [the next choice](#let-tabularr-fill-in-the-gaps) explains.

## Move a library from TVDB to TMDB

Plex recommends in [its announcement](https://forums.plex.tv/t/upcoming-change-thetvdb-metadata-support-ending-on-december-3rd/946215) that every library and every show on a TVDB order moves to TMDB's order. Steps 3 to 5 below are Plex's own. The steps before them keep a way back, and the steps after them find what the move changed. Moving a library suits files whose numbers are the same on both sites, or files that you name by TMDB. For a show whose files are numbered in TVDB's order and differ on TMDB, read [The choices](#the-choices) first.

1. [Back up Plex's database](#back-up-plexs-database-first).
2. In Tabularr, choose *Save Watch History* in the *Watch History* section of {page:Settings.Backups}, and save every account of the Plex server. An episode that moves to another season can share its watched mark with another one, as [Watched marks and an order change](#watched-marks-and-an-order-change) explains, and the save lets you put the marks back.
3. In Plex, open the library's menu, choose *Manage Library* and then *Edit Library*, and open *Advanced*. Set Episode ordering to "The Movie Database", and save the library.
4. Find the shows that have an order of their own, because a show's own order wins over its library's. Edit each show in the library, open *Advanced*, and look at Episode ordering. A show that says "TheTVDB (Aired)", "TheTVDB (DVD)", or "TheTVDB (Absolute)" keeps that order after step 3, so set it to "The Movie Database (Aired)" or to Library default, and save the show.
5. Choose *Manage Library* and then *Refresh All Metadata* in the library's menu. A new library default changes nothing until the library is refreshed, and a scan does not refresh it.
6. Look for the episodes that Plex could not match, with the filter that [Find the episodes Plex could not match](#find-the-episodes-plex-could-not-match) describes. In Tabularr, the *Episode Matching* views on {page:ReviewMatches} show which order has the most files of each series at the same episode number.
7. Run [Restore Watch History](/manual/system-tasks/restore-watch-history) as a dry run with the save from step 2. It lists every watched mark that the move changed, and a run that is not a dry run puts them back.

Saving the new order and a scan change nothing, and only *Refresh All Metadata* puts the new order to use. In a library of 22 shows, for example, the refresh changed one show, in which one episode became Episode 22 with no summary. The Unmatched filter listed exactly that episode, and the watched marks stayed where they were.

A show whose episodes are named wrong after the move needs one of [the other choices](#the-choices), such as a TMDB episode group or a `.plexmatch` file. To undo the move, put Episode ordering back to what it was in step 3 and step 4, and refresh the library again. Going back does not mend a watched mark that the move changed, as [Watched marks and an order change](#watched-marks-and-an-order-change) says, so compare the marks with *Restore Watch History* again afterward.

## Use a TMDB episode group for one show

<!-- fold What is an episode group? -->

People at TMDB make other orders for a show and call them episode groups, such as one that puts 36 episodes into three seasons. Plex offers some of them beside its usual orders.

<!-- /fold -->

1. Open the show's menu and choose *Refresh Metadata*. A show last refreshed before November 2026 lists no group until you do.
2. Edit the show and open Episode ordering under *Advanced*. A group reads as "The Movie Database" with its name behind it, such as "The Movie Database (Seasons)".
3. Choose the group whose numbers are the ones in your file names. Plex refreshes the show by itself.
4. Go through the episodes. Every name should match its file.

Only the groups Plex lists can be chosen. Plex lists a group only when it holds nearly all of the show's episodes, so most shows list none, and a group you see on TMDB may be missing. Plex has said that it is working on this, so a group that is missing today may be listed later. Choose *Refresh Metadata* on the show and look again.

A group's own season names are lost. Every season is Season 1, Season 2, and so on, in the order the group lists them. A list that is mostly specials becomes Specials and does not count as a season. If no group numbers the episodes the way your files do, set the order back to Library default.

## Use a .plexmatch file for one show

<!-- fold What is a .plexmatch file? -->

It is a small text file in the show's folder that tells Plex which episode a video is. Plex reads it when it scans the folder. Your videos keep their names, and so does Sonarr.

<!-- /fold -->

Use it for a show whose files are not all at their own episode numbers in any order Plex lists. Each line names one file and the TMDB episode it holds, so the show stays on TMDB's order and every file with a line shows the right episode.

Tabularr writes the file with [Write .plexmatch Files](/manual/metadata-tasks/write-plexmatch-files), for the episodes it is sure of, and takes it away with [Remove .plexmatch Files](/manual/metadata-tasks/remove-plexmatch-files). It saves what you watched first and puts it back after.

- A file that holds two episodes gets no line, because a line can name only one episode.
- A renamed file loses its line. Tabularr keeps the lines of the files it renames itself.
- Deleting the file does not take back what it said. It has to be emptied and scanned first, which the second task does.
- Sonarr can write a `.plexmatch` of its own under *Settings → Metadata*. It is off unless you turned it on, and it replaces the other file.
- A show in a library on NFO files does not read the NFO files of the episodes a line names.

## Use NFO files from Sonarr

<!-- fold What is an NFO file? -->

An NFO file is a small text file beside a video that says what the video is: its title, its season and episode number, and a summary. Plex can read those files in place of looking the episode up online. Sonarr can write them from what it already knows, which is TVDB's numbering.

<!-- /fold -->

The files keep TVDB's numbers and names as Sonarr has them, specials included. A show in two seasons of 12 that TMDB counts as one season of 24 keeps every number and every name right this way, in a new library and in one that was on TMDB's order before.

It needs Plex 1.43.1 or newer, and Sonarr. [Write NFO Files](/manual/metadata-tasks/write-nfo-files) writes the same kind of file from the values in Tabularr, for movies too. Use one of the two for a show, because each would replace the other's files.

### A show in its DVD order or in absolute numbers

*Write NFO Files* handles both kinds in a library on Plex NFO Series, as these two shows with Sonarr 4 show.

- The first show has its files named in its DVD order with the episode titles, such as `Wonderfalls - S01E03 - Karma Chameleon.mkv`, while Sonarr numbers it in the order it aired. Every one of its 13 episodes shows under its own title, with Sonarr connected to Tabularr and without it. Where Sonarr put a file on another episode, Tabularr goes by the title in the file's name.
- The second show has its files named by their number in the whole series, such as `Hajime no Ippo (2000) - 076 - The Boxer's Fist.mkv`, with no season folders. With Sonarr connected, every one of its files stands at its own number in season 1, which is where Plex puts such a name, and that includes the three that TVDB lists as specials. One of them carries TVDB's title, A Step Further, where TMDB says One Step Further. A file in a `Season 02` folder stands in season 2 at its number.
- Without Sonarr, Tabularr writes no file for videos named by their number alone, because nothing tells it which episode each number is, and Plex calls each one by its number, such as Episode 76.

### What it costs

- Every show needs a `tvshow.nfo`. Without one Plex reads no episode file either, and the show has no data at all. Sonarr writes it.
- An episode without an NFO file is called Episode 5, with no summary. Plex does not look it up elsewhere.
- The picture of an episode is a frame of the video unless a picture lies beside it. Plex's own posters of shows and seasons go as well. Turn Sonarr's pictures on to have them.
- The names of seasons are lost. They are Season 1 and Season 2.
- A content rating is the show's, and an episode has none of its own.
- A collection you made by editing a show is lost on the switch, and does not come back, unless it was locked. Locked titles and collections stay.
- The library has no Episode ordering while it is on NFO files.
- A file that holds a number of its own in its file name and another in its NFO file is not read. Sonarr's two always agree.
- A show folder with a `.plexmatch` file that lists episodes does not read the NFO files of those episodes.
- Music has no such agent.

### Turn the files on in Sonarr

1. Open *Settings → Metadata* in Sonarr and choose Kodi (XBMC) / Emby.
2. Turn on *Enable*, Series Metadata, and Episode Metadata. Turn on Series Images, Season Images, and Episode Images too, so Plex has posters.
3. Leave Series Metadata URL off. With Series Metadata off and that on, Sonarr writes a `tvshow.nfo` that holds an address and no data, and Plex cannot read it.
4. Choose Update All on the *Series* page, or Refresh & Scan on one show. Sonarr writes nothing until it looks at a show again, and then it writes the files for the episodes you have already.

> [!CAUTION]
> Sonarr overwrites a `tvshow.nfo` or an episode's NFO file that another program or you wrote, when it adds the series with this turned on. Copy such files elsewhere first.

Sonarr leaves a file that you edited by hand alone until its own data for it changes, and writes a deleted file again. It renames and deletes the files along with their video, and leaves them where they are when you turn the option off.

### Try it on a test library first

Make a new library, and leave the one you have as it is. A new library changes no watched mark in the old one, and deleting it deletes no video.

1. Put a copy of one show in a folder of its own. Choose a show that another library holds as well, so you can compare.
2. Turn on the files in Sonarr for that show, or copy its NFO files along.
3. In Plex, choose *Add Library*, TV Shows, and the folder. Under *Advanced*, set *Agent* to Plex NFO Series.
4. Compare the two libraries. Check the specials, a file that holds two episodes, and the pictures.

What you watch in the test library is remembered apart from your real library. If you switch the real library later, Plex adds those plays to the same episodes, so mark nothing in the test library that you do not want there.

Delete the test library when you are done.

### Switch a library

1. Back up the database, as above.
2. Choose *Save Watch History* in the *Watch History* section of *Settings → Backups* in Tabularr, and save every account of the Plex server. The switch gives every episode the ID in its NFO file, and Plex keeps the watched marks under that ID from then on. A save keeps each person's marks by file and by episode, apart from Plex's database. If marks are wrong after the switch, or after you go back, [Restore Watch History](/manual/system-tasks/restore-watch-history) compares the save with Plex in a dry run and puts back what changed, without undoing what was watched since the database copy.
3. Make sure Sonarr has written the files of every show in the library. A show without its `tvshow.nfo` loses its data.
4. Edit the library, choose *Advanced*, set *Agent* to Plex NFO Series, and save.
5. Choose *Refresh All Metadata* from the library's menu. The switch does nothing until you do, and a scan does not do it.

<!-- fold What does a save of the watch history hold? -->

Plex keeps who watched what in its database, under its own number for each episode. A save from Tabularr is a copy of that for every account: what each person watched, how often, when last, where they stopped, and their rating. It changes nothing in Plex. [Save Watch History](/manual/system-tasks/save-watch-history) explains it, and a restore needs *Allow Writing Watch History* turned on under Plex Permissions in *Settings → Connections*.

<!-- /fold -->

Watched marks, how far you got in an episode, your own ratings, and labels stay with their episodes.

> [!CAUTION]
> Plex keeps watched marks by the ID in the NFO file. If two episodes carry the same ID, Plex adds their marks together, and going back does not take them apart. Two episodes that share an ID share one mark, so a restore cannot part them either. Sonarr gives every episode an ID of its own. Check before you use files you made yourself or that a program other than Sonarr made.

### Keep it up to date

Plex reads an NFO file when it adds a video. It does not read one that changes or arrives later when it scans. Choose *Refresh Metadata* on the show when an episode is called Episode 5 and its file is there, or after you edit a file.

[Write NFO Files](/manual/metadata-tasks/write-nfo-files) asks Plex for that metadata refresh of each show and movie it wrote for, once its run is over, when Plex's *Scan Requests* takes Tabularr's changes. Sonarr's files get no such metadata refresh from Tabularr.

### Go back

1. Edit the library, choose *Advanced*, set *Agent* to *Plex Series*, and save.
2. Choose *Refresh All Metadata*.

Plex brings back its names, its pictures, and its own IDs, and the order the library had. Watched marks stay, and so do the posters you uploaded. A collection of a show that was not locked does not come back.

## Let Tabularr fill in the gaps

Tabularr can answer Plex as a second provider behind *Plex Series*. *Plex Series* still looks every episode up on TMDB, and Tabularr fills in the name, the date, and the summary of an episode that Plex left empty, from TVDB's numbers that your files have. The finale of Friends, for example, is one episode on TMDB and two files from Sonarr, and Tabularr gives the second file its name, The Last One (2).

It needs Plex Media Server 1.43.0 or newer, and Plex calls the feature experimental. What it costs:

- The library switches to the agent *Tabularr Metadata Provider (TV Shows)*, which keeps *Plex Series* as its primary provider and has the provider *Tabularr Metadata Provider (TV Shows)* behind it. *Add to Plex* in Tabularr does that for the libraries you check, or you do it by hand in Plex.
- Tabularr needs a TVDB connection with an API key of your own, because TVDB allows its text to be passed on only under your own key. A TMDB connection alone has nothing to add for such episodes, because TMDB counts them the way Plex does.
- Plex refreshes all the metadata of the library when it switches, which takes a while on a large library.

What it does not do:

- *Plex Series* still decides which episode a file is. A file whose number belongs to another episode on TMDB keeps that other episode's name and summary, because Plex has text for it and Tabularr only fills in what is empty. Use TMDB's order, an episode group, a `.plexmatch` file, or NFO files for those.
- It sends no picture but TMDB's still image of an episode it fills in.
- It fills in nothing in a season that *Plex Series* doesn't have at all, because Plex never asks about such a season. [A season stays Season 4](tabularr-metadata-provider.md#a-season-stays-season-4-with-episode-1-and-episode-2) says what to do.
- It answers nothing about an episode Tabularr is not sure of.

[Tabularr Metadata Provider](tabularr-metadata-provider.md) takes you through every step, how to check one episode, and how to go back. Plex keeps the text Tabularr gave when you go back.

## A movie kept as a special

Some people keep a movie that belongs to a show as one of the show's specials, in its `Season 00` folder, because TVDB lists the movie there. TMDB never lists a movie inside a show. So under TMDB's order Plex shows the movie under the name of whatever special TMDB has at that number, as a matched episode and without a warning, such as the name of a gag reel or of another extra. Where TMDB has no special at that number, the movie is called Episode 5.

A movie belongs in a movie library, where Plex looks it up as a movie. Move it there in one of the two ways below, and keep a copy of the video until Plex shows the movie.

<!-- fold What is a special? -->

A special is an episode that belongs to no season of a show, such as a holiday episode, a short, or a movie. Plex keeps the specials of a show in its Specials, which is season 0, and files them in a folder called `Season 00`.

<!-- /fold -->

### Move it with Radarr

1. On the Movies page of Radarr, choose Add New and search for the movie. In the dialog, set Root Folder to the folder of your movie library, leave Start search for missing movie off, and choose Add Movie. Radarr makes a folder for the movie and downloads nothing.
2. Move the video from the show's `Season 00` folder into the folder that Radarr made.
3. Open the movie in Radarr and choose Refresh & Scan, so that Radarr finds the video.
4. Open the show in Sonarr. The special now shows as missing, so click the bookmark beside it to stop monitoring it, and Sonarr does not look for it again.
5. In Plex, choose Scan Library Files from the menu of the movie library, and then from the menu of the TV library.

### Move it without Radarr

1. In the folder of your movie library, make a folder named for the movie with its year in brackets, such as `Movie Title (2017)`.
2. Move the video into that folder, and give it the same name, such as `Movie Title (2017).mkv`, as [Plex's page on naming movies](https://support.plex.tv/articles/naming-and-organizing-your-movie-media-files/) shows.
3. Choose Scan Library Files from the menu of the movie library, and then from the menu of the TV library.

If Sonarr holds the show, stop monitoring the special there too, as in step 4 above.

## A show that TMDB splits into several shows

TVDB sometimes keeps several stories as one show with a season for each, where TMDB has a show of its own for each story. An anthology that tells a new story under a new title every season is the usual case. Under TMDB's order Plex matches the whole TVDB show to just one of the TMDB shows, and that need not be the first. When Plex takes the second story's show, for example, the files of season 1 show the episodes of the second story, as matched episodes without a warning, and the files of season 2 are called Episode 1 and Episode 2.

The way out is a folder for each season, named for its own TMDB show. With the folders below, Plex shows each story as a show of its own, with every episode right.

1. [Back up Plex's database](#back-up-plexs-database-first).
2. Look up each season's show on TMDB's website, and note its title and the year it started.
3. Beside the show's folder, make a folder for each season, named for its TMDB show and that year, such as `Second Story (2020)`, with a `Season 01` folder inside it. Leave TVDB's ID out of the name. That ID names the whole TVDB show, so a folder that carries it is matched to the same TMDB show as before.
4. Move each season's videos into the `Season 01` folder of its new show, and rename them so that their season is 01, because Plex reads the season and the episode from the file name. A file that was `S02E01` becomes `Second Story (2020) - S01E01.mkv`.
5. Move every season, the first one too, so that the old folder is left empty, and then delete it. A season left in the old folder is still matched to the TMDB show that Plex chose before, and Plex joins it with the new folder of that show into one show that has two copies of each episode.
6. Choose Scan Library Files from the library's menu.

### What it costs with Sonarr

Sonarr keeps such a show as one series, in one folder and in TVDB's numbers, and it cannot follow the split.

- After the move, Sonarr finds none of the moved videos, so it shows those episodes as missing and may download them again into the old folder when it searches for missing episodes. Stop monitoring the moved seasons in Sonarr, or remove the series from Sonarr and keep its files.
- A new season of the show arrives in the old folder with TVDB's numbers, or not at all when the series is no longer in Sonarr, so you move each new season by hand as above.

## Watched marks and an order change

A change of the order keeps watched marks, positions, and ratings with their files, with two exceptions.

| What can happen | When |
|---|---|
| Two episodes share one mark, or a count of 1 becomes 2 on one file and none on the other | An episode moves to another season. In three shows, for example, it touched 2 of 62 files, 8 of 54, and 16 of 91 |
| Marks move to other episodes in another library that holds the same show | You keep a show in two libraries, such as HD and 4K |

Going back does not mend the first one. It is safe where every episode keeps its season. Back up the database before you change the order of a show whose seasons change.

A poster you uploaded stays. Plex's own picture of an episode is replaced, even when you locked it.

## The order is one for the whole server

The order belongs to the show, not to the library. A show kept in an HD library and a 4K library has one order, and changing it in one changes it in the other at that library's next refresh. It stays with the show when you remove the show and add it again.

On NFO files it is the other way round. Switching one of two libraries moves the watched marks to it, and the other shows those episodes as unwatched until you switch it too or go back. Switch both, or neither.

## IDs in the folder name

Plex reads an ID such as `{tvdb-12345}` or `{tmdb-67890}` in the folder name.

- The last ID wins. `Show (2020) {tvdb-12345} {tmdb-67890}` follows TMDB's.
- An ID beats the title and the year. A wrong ID matches another show without a word.
- A dead ID, one that no show has, unmatches the show. Plex does not fall back to the title.
- With no ID, nearly every show still matches by its title and year. In a library of 1,000 shows, for example, 994 matched and 3 took another show.
- In a library on NFO files the ID in the folder name counts for nothing.

So check a TMDB ID before you add it behind TVDB's, because the show then follows TMDB's.

### Rename a folder

A folder renamed whole keeps its modified time, and that is what trips Plex. After a folder rename through Sonarr, Plex's next library scan finds the videos at the new place and keeps their marks, but it reads the subtitle files beside the videos again only in a folder whose modified time changed. So the subtitles stay listed at the old place and do not play until you choose *Refresh Metadata* on the show. A movie's folder is the same, and so is Radarr. Moving the files into a newly made folder, or renaming the files inside a folder, video and subtitle together, causes no such trouble, because the folder's modified time changes. Measured on Plex Media Server 1.43.6.11212 in a library of 230 shows.

[Rename Title Folders to Match Media Manager](/manual/rename-tasks/rename-title-folders-to-match-media-manager) has Sonarr or Radarr rename the folder, sets the modified time of the renamed folder and the folders inside it, and then asks Plex for a library scan of that one folder, when Plex's *Scan Requests* takes Tabularr's changes. Plex then reads the subtitles again by itself, and no metadata refresh is needed. The Plex connection's *Allow Setting Folder Times* turns the first step off, and Plex is then asked to refresh that one title's metadata once it lists the title at its new folder. A folder that Sonarr or Radarr renames on its own keeps its time, so choose *Refresh Metadata* on that show in Plex.

> [!CAUTION]
> Turn off Empty trash automatically after every scan, in Plex's library settings, before you rename folders. With it on, a scan that looks at the old folder before the new one removes the show and adds it again as new, and the date it was added and the collections you put it in are lost. Turn it on again when the renames are done.
