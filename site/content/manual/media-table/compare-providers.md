---
title: Compare providers
description: Compare Providers lists where TMDB and TVDB disagree about the titles in your library, such as a title one site has and the other lacks, a record that does not name its match on the other site, or a series the two sites split into seasons differently. It is for users who add data to TMDB or TVDB, and nothing in it holds up your library.
order: 10
parent: metadata-matches
where:
  - Metadata Matches
  - Media Table
covers:
  - src/Web/Views/partials/review-matches-compare.php
  - src/Web/Services/CompareProviders.php
  - src/Web/Repositories/CompareProvidersRepository.php
  - src/Web/Repositories/CompareSites.php
  - src/Web/Presenters/CompareSide.php
  - src/Web/Presenters/CompareFigures.php
  - src/Web/Presenters/CompareTitleRow.php
  - src/Web/Presenters/CompareRecordRow.php
  - src/Web/Presenters/CompareSeasonsRow.php
  - src/MetadataProvider/Support/MetadataProviderTitlePage.php
---

## What Compare Providers is for

TMDB and TVDB are two websites that list movies and series, and anyone with an account can add to them. Tabularr reads both, so it can see where they disagree about the titles in your library: a title that one site lists and the other does not, a record on one site that does not name its record on the other, and a series that the two sites split into seasons differently. *Compare Providers* in {page:ReviewMatches} lists each of these, with buttons that open the right page on the site that lacks the data.

Nothing in *Compare Providers* waits for you. Your files play as the right episodes whether or not you fix anything here, so its counts are gray, it is never the area the overview suggests, and *Matches* in the top bar never counts it. Fixing a site helps every Tabularr user and everyone else who reads that site.

<!-- fold Why do TMDB and TVDB disagree? -->
Each site is written by its own users, and each one adds what they know. A small series may be on one site for years before someone adds it to the other. Each record on one site can name the same title's record on the other, but only when someone wrote that ID in. And the two sites often split a series into seasons in different ways, because one follows how the series first aired and the other how it was sold on disc or streamed.
<!-- /fold -->

*Compare Providers* needs both TMDB and TVDB turned on in {page:Settings.Connections}. While either one is off, its views say so and link to that page.

## Where to find it

*Compare Providers* is the last area of the *Matches* list down the left side of {page:ReviewMatches}, under *Media Server Matching*. It holds three views, *Compare: Only on TVDB* or *Compare: Only on TMDB* by the side you chose, *Compare: Unlinked Records*, and *Compare: Different Seasons*, each with its count. The overview has a card for it after the three steps, with a dashed circle in place of a step number, which counts what each view lists for each site. The card's button, Open Compare Providers, opens the area, and the area's own address, `/metadata-matches/compare`, opens the first of its views that lists something.

The switch at the top of every view chooses which site's data to compare: What TVDB Has and TMDB Lacks, or What TMDB Has and TVDB Lacks. The view stays the same when you switch, and the counts in the *Matches* list follow the side you chose. The *Suggested* box names the first view with something listed on that side, such as “Start with 15 titles that TVDB has and TMDB lacks.”, and ends with a button that opens that view and is named after it, such as “*Open Compare: Only on TVDB*”.

Each view that lists something says “Metadata from TVDB” under its description, with a link to TVDB, because it shows TVDB's IDs or seasons and TVDB's terms ask for that link.

The search field on the right of each view's toolbar keeps the titles whose name, year, or folder name holds the text you type. A search of only digits, such as `467036`, also finds the title that has that ID on TMDB or TVDB. The line above the list says how many titles the search finds.

## Only on TVDB or TMDB
<!-- earlier name: missing-titles -->

*Compare: Only on TVDB* and *Compare: Only on TMDB* list every title that has a match on one site while the other site's search found nothing for it, or while you marked it as not on the other site. Each title has a box of its own, drawn as the titles of *Title Matching* are, with a bar across its top that says which site it is not on. Each box shows:

- the title's poster, its name and year, and its folder
- whether it is a movie or a series, and what its files tell Tabularr, such as the runtime and the audio languages
- its ID on the site that has it, as a link to the title's page there
- what Tabularr knows that may help, such as “Sonarr names TMDB 314622, so TMDB may list it under another name.”
- *Search Match*, which searches the site that lacks the title, so you can choose its match there as soon as the site lists it
- a button that opens the title's page in Sonarr or Radarr when the ID comes from one of them, so you can see the ID it names and change the title there when the box says to

*Details* on a title opens the same comparison as on the *Matched* views of *Title Matching*: what Tabularr knows of the title beside what the record of the site that has it says, with a line under it that names the site Tabularr holds no record from.

When Sonarr or Radarr names an ID on the site that lacks the title, and that site answered Tabularr that it has no record with that ID, the site deleted the record or merged it into the record of another title. The box then says so, and says what to do about it. It has no *Add to* button, because adding the title again would make a second record of it. Search the site for the title it was merged into instead, and choose that record with *Search Match*.

*Search Match* changes only Tabularr's match, and Sonarr or Radarr keeps naming the old ID. Sonarr lists a series under its ID on TVDB and Radarr lists a movie under its ID on TMDB, and neither can change that ID for a title it holds, so when the old ID is the one Sonarr or Radarr lists the title under, the box says to remove the title there without deleting its files, and to add it again under the new ID. Any other ID, such as the ID on TMDB of a series in Sonarr, is one Sonarr or Radarr reads from its own metadata source, so it names the new ID once that source does, and the box says that nothing is left to do there.

| Button | Opens |
|---|---|
| Search TMDB or Search TVDB | That site's search for the title's name, so you can check whether the site lists it under another name |
| Add to TMDB or Add to TVDB | That site's page for adding a movie or a series. TMDB shows its sign-in page first and then the page for adding, and TVDB's page for adding a movie asks for the movie's TMDB ID first |

A search that found nothing is a strong hint that the site lacks the title, but not proof, because the site may list it under a name the search did not try. The titles whose search found more than one candidate are not listed here, because the site has them, and they wait on *With Candidates* of *Title: No Match* in *Title Matching* instead. The line under the list says how many there are and links there.

On the side of What TMDB Has and TVDB Lacks, the best known titles come first, by the number of votes they have on TMDB, once Tabularr has fetched their counts of votes. Until then the titles are listed by name, and the line under the list says nothing about votes.

A scan does not search the site again for a title whose folder name has not changed. So once you have added a title, use *Search Match* in its box to match it.

## *Compare: Unlinked Records*
<!-- earlier name: unlinked-records -->

*Compare: Unlinked Records* lists the titles that have a match on both sites, whose record on one site names no record on the other, or names a different record from the one Tabularr matched. Each row shows two links. Under *Links to TVDB* are the ID of the TMDB record and the ID on TVDB that it names, and under *Links to TMDB* are the ID of the TVDB record and the ID on TMDB that it names, with each site's logo over its IDs. The arrow between the two IDs of a link points from the record to the ID it names, and it points both ways when the record it names names it back. *Names none* stands where a record names no record on the other site. Each record's own ID is plain text you can select and copy, and the small button after it opens the record's page on its site in a new tab.

*All*, *Names Another Record*, and *Names None* on the left of the toolbar narrow the list, and each shows how many titles it holds. A record that names another record may be right when Tabularr matched the title to the wrong record on the other site, so look at both records before you change one.

The records that name another record come first, because each of them holds an ID to correct, and the records that name none come after them. In each of the two parts, the records that the title's record on the other site names in return come first, because there the two sites already agree on one side of the link, and titles that tie are listed by name. The line under the list says the same.

The button on each row opens the page on the site that lacks the link where you edit the record's IDs. Both sites ask you to sign in before they show it. TVDB's edit page has an address made from the record's name, which Tabularr learns when it fetches the record, so until it knows that address, the row's button opens the record's own page on TVDB instead, and you start editing from there.

The side of What TVDB Has and TMDB Lacks lists only series, because TMDB's record of a movie has no place for a TVDB ID. On the other side, the IDs a TVDB record names are read when Tabularr fetches the record, so a change you make on TVDB shows here after the next update of that title.

## *Compare: Different Seasons*
<!-- earlier name: different-seasons -->

*Compare: Different Seasons* lists the series that the two sites split into seasons differently: the same episodes, with a different number in each season. Each series has a card with a table of how many episodes each season holds, one season to a column, the same table the views of *Episode Matching* show. Its rows are:

- *On Disk*, for your own files
- each TMDB order Tabularr keeps
- TVDB's aired order

The TMDB order with the most of your files at the same episode number says *Closest*.

<!-- fold What is an episode order? -->
An episode order is one way of numbering a series' episodes into seasons. TMDB keeps its own order and can hold others, which it calls episode groups, such as the order of the DVDs. Tabularr uses the order with the most of your files at the same episode number, as [Episode orders](episode-orders.md) describes.
<!-- /fold -->

The *Compare* picker in the toolbar chooses the two rows that every table on the page compares, as it does in *Episode Matching*, and [Episode orders](episode-orders.md) describes it. It starts on *TVDB Aired* against *Closest TMDB Order*, which marks each season where that order holds a different number of episodes than TVDB's, and a badge above each table says how many differ, such as “3 of 3 seasons differ.” This browser remembers the pair you choose, so the picker opens on that pair the next time. A series is listed when its seasons on the two sites differ, not counting specials or seasons with no episodes.

The series in which the most seasons differ come first, counted between *TVDB Aired* and *Closest TMDB Order* whatever pair the picker shows, so with that pair the counts in the badges go down from the top of the first page. A season that only one of the two lists counts as a season that differs, and the specials do not count. Series in which as many seasons differ are listed by name. When you choose another pair in the picker, the marks and the badges follow it, but the order of the list stays the same. The line under the list says what comes first.

On TMDB's side, which the switch at the top of the view names What TMDB Has and TVDB Lacks, a series is listed when TVDB's seasons differ from those of the TMDB order Tabularr uses for the series, which is not always *Closest TMDB Order*. When the closest order splits the series as TVDB does, no season differs between *TVDB Aired* and *Closest TMDB Order*, so the series comes last, and in place of “No season differs” its badge names the order Tabularr uses, such as “The seasons differ from TVDB Aired only in TMDB DVD, the TMDB order Tabularr uses for this series.” The line under the list says so too while such a series is on the page.

| Side | Lists |
|---|---|
| What TVDB Has and TMDB Lacks | The series whose seasons no TMDB order Tabularr keeps splits as TVDB does. An episode group on TMDB with TVDB's seasons gives every Tabularr user that order to choose |
| What TMDB Has and TVDB Lacks | Every series whose seasons on TVDB differ from those on TMDB |

*Open in Episode Matching*, before the site buttons, opens the series' card under *Episode Matching* in the same tab, with the series found by its TMDB ID, because a series' episode order is changed only on its card. A series that no view of *Episode Matching* lists yet, because Tabularr has not compared its files with the episode orders of TMDB and TVDB, says so under its IDs instead. *TMDB's Episode Groups* opens the part of the series' edit page on TMDB that holds its episode groups, which asks you to sign in first. *TVDB's Seasons* opens the series' page on TVDB at its *Seasons* tab, which shows the aired order first and each other order, such as the DVD order, as a tab beside it, so choose the tab of the order the table compares. The page opens at once, where TVDB's page of every season in one order takes a long time to load. Its address holds the series' name as TVDB writes it, which Tabularr learns each time it reads the series from TVDB, such as in *Scan & Update* or [Get Latest from TVDB](/manual/system-tasks/get-latest-from-tvdb), and until then the button reaches the same page through the series' *TVDB ID*.

## What it cannot tell

*Compare Providers* compares only what each scan keeps of both sites. It sends no request to TMDB or TVDB, so its lists change after the next scan or update, not when you change something on a site.

- Tabularr compares only the TMDB orders it has stored, so an order added to TMDB since may already split a series as TVDB does.
- Tabularr compares only the TVDB order it uses for each series, so another TVDB order, such as DVD, may already split a series as TMDB does.
- A title on neither site, or with a match on neither, is not listed anywhere here.
