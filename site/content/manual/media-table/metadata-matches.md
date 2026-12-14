---
title: Metadata Matches
description: Metadata Matches checks that each movie and series has its right match, and that each episode plays as the right one, in three steps with an overview of what waits in each. Its Title Matching step lists the titles a metadata provider's search could not decide, so you can confirm the right candidate, search again, mark the title as not on the provider, or hide it.
order: 8
where:
  - Metadata Matches
  - Media Table
covers:
  - src/Web/Views/pages/review-matches/index.php
  - src/Web/Views/pages/review-matches/overview.php
  - src/Web/Views/partials/review-matches-overview.php
  - src/Web/Views/partials/review-matches-menu.php
  - src/Web/Views/partials/review-matches-tabs.php
  - src/Web/Views/partials/review-matches-area-head.php
  - src/Web/Services/MatchesOverview.php
  - src/Web/Presenters/MatchesOverviewModel.php
  - src/Web/Presenters/MatchesMenu.php
  - src/Web/Presenters/MatchesArea.php
  - src/Web/Presenters/MatchesStep.php
  - src/Web/Presenters/MatchesNote.php
  - src/Web/Services/TopbarCounts.php
  - src/Web/Views/partials/review-matches-content.php
  - src/Web/Views/partials/review-matches-done.php
  - src/Web/Views/partials/review-matches-search.php
  - src/Web/Views/partials/topbar-alerts.php
  - src/Web/Views/partials/provider-match-block.php
  - src/Web/Views/partials/ctx-dialog-metadata-matches.php
  - web/assets/js/app/metadata-matches.js
  - src/Web/Views/partials/provider-match-candidates.php
  - src/Web/Views/partials/provider-match-rematch.php
  - src/Web/Controllers/ProviderMatchController.php
  - src/Web/Services/ProviderMatchReview.php
  - src/Web/Presenters/ReviewMatchesQuery.php
  - src/Web/Presenters/ReviewMatchRow.php
  - src/Web/Presenters/ReviewMatchDetails.php
  - src/Web/Presenters/MovedTitleRow.php
  - src/Web/Services/MovedTitleReview.php
  - src/Library/Identity/MediaTitleMovePairs.php
  - src/Library/Identity/MovedTitleFold.php
  - src/Tasks/System/KeepAsOneTitleLauncher.php
  - task:7c4ee5d0
  - web/assets/js/app/review-matches-details.js
  - web/assets/js/app/review-matches-refill.js
  - web/assets/js/app/review-matches-search.js
  - src/Core/Database/TitleSearch.php
  - src/MetadataProvider/RequiredProviders.php
  - setting:metadata.required_movie_providers
  - setting:metadata.required_series_providers
  - src/MetadataProvider/MetadataProviderMatchDecisions.php
  - src/MetadataProvider/MetadataProviderMatchStep.php
  - src/MetadataProvider/MetadataProviderMatchReadiness.php
  - src/MetadataProvider/Matching/MatchScorer.php
  - src/MetadataProvider/Matching/MatchVerdict.php
  - page:ReviewMatches
  - task:df67aee3
  - task:46b98506
help:
  - page:ReviewMatches
  - dialog:metadata-matches
buttons:
  - Details
  - Hide
---

## The overview

{page:ReviewMatches} checks that each movie and series has its right match, and that each episode plays as the right one, in three steps. Each step is an area of the page with an address of its own.

| Area | Asks | Lists |
|---|---|---|
| *Title Matching* | Which title on TMDB or TVDB is each folder? | The titles a provider's search could not decide, those it found nothing for, those a provider is missing, those a provider has matched, and the titles found at a new folder |
| *Episode Matching* | Which episode is each file? | Every series by the episode order of TMDB or TVDB that has its files at the same episode number, described in [Episode orders](episode-orders.md) |
| *Media Server Matching* | Does Plex, Jellyfin, or Emby show the episode each file holds? | The series a media server shows with files at the wrong episode, or at no episode, each with the orders the server offers, described [there too](episode-orders.md#media-server-matching) |

A fourth area, *Compare Providers*, lists where TMDB and TVDB disagree about your titles, for users who add data to those sites. Nothing in it waits for you, so it is not a step, and [Compare providers](compare-providers.md) describes it.

*Matches* in the top bar opens the overview, which has a card for each area. A card lists its counts in a column of numbers, and the color of a number says what it asks of you:

- Teal waits for you to decide.
- Gray needs nothing from you.

A card with nothing waiting says *Nothing waiting*. Under its counts, a bar shows how much of the area is right, with a sentence such as “46,521 of 46,605 titles have every match they need.” The card of *Media Server Matching* has no bar, because Tabularr cannot tell for every episode that a server shows it right, and its sentence counts the episodes your media servers show as the wrong episode or as no episode instead, such as “Your media servers show 84 of their 46,605 episodes as the wrong episode or as no episode.” Each server counts its own episodes, so a file two servers hold counts once on each, and the count includes the files you hid, because the sentence says what the servers show. The card's button opens the area. The card of *Compare Providers* comes after the three steps, with a dashed circle in place of a step number, and counts in gray what each of its views lists for each site.

You can open the areas in any order, but work on an earlier one often clears work on a later one. A series that gets its match under *Title Matching* can be checked under *Episode Matching* and *Media Server Matching*, and the order with every file at the same episode number that you find under *Episode Matching* is often the order a media server should show the series in. So the overview suggests the first area that has something waiting, in the order *Title Matching*, *Episode Matching*, and *Media Server Matching*. The *Suggested* box at the top says what to do first there, such as “Choose a match for the 28 titles that Tabularr could not match by itself,” and ends with a button that opens the view it names and is named after it, such as “*Open Title: No Match*” in that example. The area's card is marked *Suggested*. The same box, with its button, shows at the top of the other views of that area, but not on the view it names, where it would only repeat the view's own heading. While nothing waits anywhere, the overview says so and suggests nothing.

While a Plex connection is turned on, a line below the cards asks whether you are moving your Plex libraries from TVDB to TMDB, and links to [the steps that do it](/guides/connections/plex-after-thetvdb#move-a-library-from-tvdb-to-tmdb) in the guide Plex after TVDB.

<!-- fold Why can work on one step clear another? -->
A file plays as the right episode only when three things agree. Tabularr must know which title the folder is, so it can read that title's episodes from TMDB or TVDB. It must know which episode order has your files at the same episode number, because TMDB and TVDB can each number a series' episodes in more than one way. And your media server must show each file as the episode it holds. Each area checks one of these, in that order, so a fix in an earlier area often fixes what a later area lists.
<!-- /fold -->

A card also says why it counts less than it could. While TMDB is turned off on {page:Settings.Connections}, *Title Matching* lists only the matches on TVDB, and *Episode Matching* compares your files with TVDB's orders alone. While TMDB and TVDB are both turned off, *Episode Matching* waits: its views list no series and say that it needs TMDB or TVDB, with a link to turn one on, and the series they held come back when one of them is on again. While no media server is connected, *Media Server Matching* has nothing to check, so its card says “Needs a media server” in place of *Nothing waiting* and has no button. A media server you just connected has nothing to check either until its first sync has read its series, and the card says so rather than that no media server is connected. While {setting:metadata.match_titles} on {page:Settings.Metadata} is off, a title gets its match only from Sonarr, Radarr, a media server, or its folder name, so the titles that lack a match their kind needs wait under *Title Matching* in place of the titles a search would list.

*Matches* in the top bar counts what waits in the area the overview suggests, and its tooltip says which area that is, such as “Metadata Matches, 28 titles wait under Title Matching.” While nothing waits, it shows only its icon, and its tooltip says “Metadata Matches, nothing waits.” In a window too narrow for the top bar, it folds into the button with three dots, whose menu lists it with the same count and name. While {setting:metadata.match_titles} is off, *Matches* shows only while something waits in an area. A *Metadata Matches* link under {setting:metadata.required_movie_providers} on {page:Settings.Metadata}, and one in the *Metadata Matches* dialog, open the page at any time.

## The *Matches* list

The *Matches* list down the left side of the page holds, from the top:

1. *Overview*.
2. Each area's name over its views, each view with its count.
3. *Compare Providers*, with its three views.
4. *Hidden*.

The counts take the same colors as on the overview's cards. In each of *Title Matching*, *Episode Matching*, and *Media Server Matching*, the views that wait for you come first, and the views that list every title or series of a kind follow, so each area reads the same: what needs you first, then the lists. *No Match*, the view to start with in each of the three, has the same icon before its name as the *Needs a match* band over a title on it, a person with a check mark, in the list and in the tabs. In a window narrower than 960 pixels, the list becomes two rows of tabs above the page: the areas, each with what waits in it, and under them the views of the area you are in. A row whose tabs do not fit stays on one line, and you scroll it sideways to reach the rest.

Each area has an address of its own, such as `/metadata-matches/titles`, and the address keeps the view you chose, so a reload or *Back* returns to it. An area's own address opens the view its *Suggested* box names, or its first view while nothing waits there. The box shows on the area's other views, where its button names and opens the view it counts, such as “*Open Episode: No Match*” on *Episode: Matched*, so its count is not taken for the count of the view you are on. A kept address that names a view that isn't there, such as the *Missing* view of TVDB while TVDB is turned off, opens *Title: No Match* with a line above it that says which view the address named and why it isn't there. The list and its counts update at once after each decision, together with the *Suggested* box, the counts on *All*, *Movies*, and *Series*, and *Matches* in the top bar, and again when a scan ends. A decision updates them in every other tab that has Tabularr open too, and an open overview there follows it.

## The names of the views

Each view is named by a short term for the state of what it lists, and the term means the same wherever it appears. Under each area's heading, *Show What Each View's Name Means* opens the same table for that area. Outside the *Matches* list, a view is always named with its area's short name and a colon, such as *Title: Missing TVDB*, because a term such as *No Match* names a view in three areas, and a half of a *No Match* page is named after its page, such as *Episode: No Match (Wrong Order)*. This manual names views the same way.

### Title Matching, or Title

| Name | Meaning |
|---|---|
| *No Match* | Tabularr could not match the title by itself on a provider it needs. Under With Candidates its search found more than one candidate and you choose the right one, and under No Candidates its search by the folder's name found nothing. |
| *Moved* | The title was found again at a new folder after a move. |
| *Missing* | The provider the name ends with has no match for the title yet, whatever the reason. |
| *Matched* | The provider the name ends with has a match for the title. |
| *Set by You* | You confirmed the title's match, or marked it as not on a provider. |
| *Hidden* | You hid the title or the file, so it waits for nothing. |

### Episode Matching, or Episode

| Name | Meaning |
|---|---|
| *No Match* | The order Tabularr numbers the series by does not match every file of the series at its episode number. The page has two halves, Wrong Order and No Perfect Match. |
| *Wrong Order* | Another order of TMDB or of TVDB matches every file of the series at its episode number. |
| *No Perfect Match* | No order of TMDB or of TVDB matches every file of the series at its episode number. |
| *No Episode Number* | A file of the series has no episode number in its name, so no episode is matched to it. |
| *Missing a Match* | The series has no match on TMDB or on TVDB yet. |
| *Not Fetched* | The series' episodes have not been fetched from TMDB or TVDB yet. |
| *No Episodes* | The provider the series is matched on lists no episodes for it, or you marked it as not on that provider. |
| *Matched* | The order Tabularr numbers the series by, of TMDB or of TVDB, matches every file at its episode number, whatever a media server shows. |
| *Hidden* | You hid the series from its group. |
| *Set by You* | You set the episode order Tabularr numbers the series by. |
| *Set in Media Servers* | Tabularr set the order a media server shows the series in. |

### Media Server Matching, or Media Server

| Name | Meaning |
|---|---|
| *No Match* | A media server shows some files of the series as the wrong episode, or as no episode. The page has two halves, Wrong Order and No Perfect Match. |
| *Wrong Order* | The server shows the series in an order that does not match every file, and it offers another order that matches every file. |
| *No Perfect Match* | The order the server shows the series in matches every file already, no order the server offers matches every file, the server shows only specials wrong, or Tabularr has not read which order the server shows the series in yet. |

### Compare Providers, or Compare

| Name | Meaning |
|---|---|
| *Only on* | The site the name ends with has the title, and the other site has no record of it. |
| *Unlinked Records* | A record names no record of the other site, or names another one. |
| *Different Seasons* | The two sites split the series into seasons in different ways. |

## The Title Matching views

| View | Lists |
|---|---|
| *Title: No Match* | The titles Tabularr could not match by itself on a provider they need, described [below](#titles-with-no-match) |
| *Title: Moved* | Titles found again at a new folder after a move that copied them, described [below](#titles-found-at-a-new-folder) |
| *Title: Missing* with a provider's name, such as *Title: Missing TMDB* | Every movie and series that provider has no match for, whatever the reason, and every match you confirmed whose record the provider no longer has |
| *Title: Matched* with a provider's name, such as *Title: Matched TMDB* | Every movie and series that provider has a match for, described [below](#titles-a-provider-has-matched) |
| *Title: Hidden*, the link at the end of the list | The titles you hid, on every provider, each with why it still has no match, and under *Files* the files you hid on *Media Server Matching*, each with *Unhide*. Its count holds both, and it opens on *Files* when you hid files and no titles. Its page has the heading *Hidden* and no *Suggested* box, and the list under it is headed *Hidden Titles* or *Hidden Files* with its own count |

![The *Title: No Match* view on *With Candidates*, with a folder named The Office and its three candidates](shot:review-matches "A series in a folder named only The Office, with three candidates on TMDB of that name, each with its score and a Confirm button, and the details of the first one, which show what its score is made of.")

### Titles with no match

*Title: No Match* lists the titles Tabularr could not match by itself on a provider they need, and its heading carries a person with a check mark, because a person decides these titles. A switch at the left of its toolbar parts them in two:

- *With Candidates* lists the titles whose search found more than one candidate on the provider, which Tabularr could not decide between, oldest first, each with its candidates under *Possible Matches*.
- *No Candidates* lists the titles whose search by the folder's name found nothing on the provider, which you have not decided about yet, by name, each with *Search Match*.

Each half shows how many titles it holds, and the count beside the view's name, in the *Matches* list and on the *Suggested* box holds both. The page opens on *With Candidates*, or on *No Candidates* while no title has candidates and one has none. A half that lists nothing says how many titles the other half holds, and a search that finds nothing in one half says how many titles it finds in the other. The search, *All*, *Movies*, and *Series* stay as they are when you switch halves.

### The toolbar and the kinds of title

Each view names itself over its titles with how many it lists. The toolbar under that name stays pinned under the top bar while you scroll down the list. *All*, *Movies*, and *Series* on the left of the toolbar narrow the view to one kind, and each shows how many titles of that kind the view holds. A *Missing* view opens on the kind that needs its provider, so *Title: Missing TVDB* opens on series and *Title: Missing TMDB* on movies unless you change the settings below. When that kind has none, the view says which kind holds the titles, such as “2,738 movies have no TVDB match. Choose Movies to list them.” It also links to *Compare: Only on TVDB* or *Compare: Only on TMDB*, which lists the titles that one site has and the other lacks, for users who add them to that site.

### Search

The search field on the right of the toolbar narrows the view you are on to the titles that hold each word you type in their name, their year, or their folder name, such as `alien`, `1979`, or a word of the folder's name. Each word may be in another of the three, so `little tragedies 1980` finds the title Little Tragedies from 1980, and the order of the words does not matter.

A word can also be an ID, which finds the title that has it, whatever the title's name:

| You type | It finds |
|---|---|
| A number alone, such as `85940` | The title whose TMDB ID or TVDB ID is that number, and the titles that hold the number in their name, year, or folder name |
| `tmdb-85940` or `tvdb-356032` | The title with that ID on that site only |
| `tt9348718` or `imdb-tt9348718` | The title with that IMDb ID |
| A TMDB episode group's ID, 24 letters and digits such as `638e16530e64af00deabedd4` | The series that has that episode group among the TMDB orders Tabularr fetched for it. The ID is the end of the group's address on TMDB |

A site's name may be followed by `id`, and by a dash, a colon, or an equals sign, so `tmdbid=85940` and `tvdb:356032` work too, and the braces of a folder name, such as `{tvdb-356032}`, may stay around it. A part of an ID, such as `8594`, is no ID, so it finds a title only where its name, year, or folder name holds those digits.

The line above the titles says how many it finds, and the pages below follow it, while the view's name keeps the count of the whole view and the *Matches* list and the top bar keep their own counts. The text stays in the address with the view, so a reload, *Back*, and the pages keep it, and *All*, *Movies*, and *Series* keep it too. A link whose address holds a search opens the view already searched, as the button on a series' [Order tab](episode-orders.md#on-the-order-tab) does. A view you open from the *Matches* list starts with no search.

In *Episode Matching* and *Media Server Matching* the search keeps the series of the group or the half you are on, and *Export Table as CSV* there saves what the search keeps, so the file holds what the page shows. The file is named after the area and the view you are on, such as `episode-no-match-wrong-order.csv` or `media-server-no-match-no-perfect-match.csv`, and its *Group* column names the group or the half of each row.

Capital and small letters count as the same only for the letters A to Z, so `amelie` finds a title named “Amelie”, but `AMÉLIE` does not find “Amélie”. Clear the field to list the whole view again.

{setting:metadata.required_movie_providers} and {setting:metadata.required_series_providers} on {page:Settings.Metadata} decide which providers each kind needs, and so which providers *Title: No Match* asks about: TMDB for movies and TVDB for series unless you change them. Radarr identifies a movie by its TMDB ID and Sonarr a series by its TVDB ID, so a title missing only the other provider usually needs nothing from you, and the overview counts it in gray. A change to these settings shows on the page as soon as it is saved, without a scan. Choose *Both* to be asked about every provider, or open a *Missing* view to see what one provider lacks.

While {setting:metadata.match_titles} is off, *Title: No Match* holds nothing and says so, because no scan searches a provider by name then.

A title leaves the page by itself once Sonarr, Radarr, a media server, or its folder name gives it the provider's ID, at the next scan that reads it. A provider whose connection is off has no titles here. A title that has waited six months is searched again by the next scan, because the provider's terms don't allow its candidates to be kept any longer.

*Hide* puts a title out of the way without deciding anything about it. It leaves *Title: No Match*, that provider's *Title: Missing* view, and the count in the top bar, and is listed under *Hidden* instead. It stays hidden through every later search until you choose *Unhide*. A hidden title that gets a match leaves *Hidden* by itself, since it is no longer missing anything. Hiding a title on TMDB doesn't hide it from TVDB's lists.

*Hide*, and *Unhide* on *Hidden*, update the page you are on in place, so the rows after the one that left move up, the page stays scrolled where it was, and the view's count and the pages follow. Every other title keeps its open *Details*, and an *Episode Matching* card stays open on its order. The focus moves to the same button of the next row, or of the row before when no row follows, so you can hide one row after another from the keyboard. When the row was the only one on the last page, the page before it opens. *Hide* on a card under *Media Server: No Match* does the same.

Each title's box opens with a bar across its top, which says *Needs a match* for a title you haven't decided on yet, with a person with a check mark for a title with candidates on *Title: No Match*, or what the title holds, such as *Matched* with a check, so you can see where one title's possible matches end and the next title begins as you scroll. Then come the title's own poster, its folder, and the provider it is waiting on. On a *Missing* or *Hidden* view, a mark above its name says why it has no match, and a line under it separates the title from its candidates. Under its name is what its files tell Tabularr: runtime, audio languages, and, for a series, seasons and episodes. Then come the IDs it already has, each after its site's name, which links to the title's page on that site. Pointing at an ID shows a button after it that copies the ID alone. An ID that its own site, TMDB or TVDB, answered it no longer holds is marked *No longer exists*, and pointing at the mark says that the site deleted the record or merged it into the record of another title. Then come the other names its sources give it, which are shown in quotation marks when there are several or when one holds a comma, so a name such as “Crouching Tiger, Hidden Dragon” reads as one name. Its candidates follow under *Possible Matches*. A candidate shows:

- its poster
- its name and year, followed by the button *Edit on* the provider
- its original title and language
- its ID on the provider
- how well each signal agreed with your files
- its score, in a column of its own
- a double chevron that opens its *Details*
- *Confirm*

A poster the provider doesn't send leaves the candidate's frame empty, with the *Metadata Matches* icon in it. Its ID, such as TMDB 949, links to the title's page on the provider's site, so you can check it there. The button *Edit on* the provider opens the title's edit page on TMDB or TVDB in a new tab, where you can correct the record for everyone who uses that site. A TVDB movie whose address name Tabularr doesn't know yet has no such button, because TVDB names a movie's edit page by it.

*Details* shows why each candidate scored as it did. The switch after *All*, *Movies*, and *Series* opens it for every title, and each view remembers its own choice in this browser, so turning it off on one view leaves the others as they were. Every *Matched* view starts with it on. The *Details* button on a title opens or closes it for that title's candidates, and the double chevron at the right of a candidate opens or closes it for that candidate alone. The chevron points up while the candidate's *Details* are open. Under each candidate a small table lists every signal with what Tabularr knows of your title under *In Tabularr* on the left, with the source that gave the most of its details in brackets, such as “In Tabularr (from Sonarr)”, and the candidate's value on the right, under the provider's logo or name, then how well they agreed, such as *Runtime* 55m against 57m at 98%. Under the candidate's side of the *Seasons* row of a series, a line says how many of the episodes on disk the record holds, such as “Holds 14 of the 15 episodes on disk”, because that is what the row's score measures. Its last row, *IDs on Other Sites*, lists each side's IDs on TMDB, TVDB, and IMDb, one on each line. The site's name before each ID is a link to that title's page on the site, pointing at the ID shows the button that copies it, and an ID the site no longer holds is marked *No longer exists*, as above. A title, another name, or an ID wraps onto a second line where it is longer than its column, and any other value too long for its column ends in an ellipsis and shows whole when you point at it. A row whose signal scored in full, at 100%, is a match, and its values are shown in the ordinary text color. A row that scored less stands out, so the rows to check are the ones you notice first. A match means only that the signal scored in full, so two values that read differently can still match: *Seasons* 1 season, 6 episodes against 1 season, 15 episodes scores in full when the provider lists every episode you have on disk, and a runtime a few minutes from the provider's can score in full too. Opening it doesn't contact the provider.

After *Confirm*, the title's box shows the record you confirmed the way its candidate looked, in a green box: its poster, its name and year, and under them a line in green such as “Confirmed as this title's TMDB record.” If the record's name or year differs from what Tabularr knows of the title, the line names the title as Tabularr knows it, such as “Confirmed as the TMDB record of the title Tabularr knows as Severance (2021).” Under it, the candidate's table lists only the signals where the record and your title disagree, each with its *Edit on* button, or one line says the record agrees with everything Tabularr knows.

A Plex server that takes the title's text from the [Tabularr Metadata Provider](/guides/connections/tabularr-metadata-provider) needs no refresh by hand. Tabularr asks that Plex to refresh the title once the provider's details are fetched, so Plex shows the new text, and the line says so, such as “Then Plex on Attic refreshes the title to take the new text.”, and when that Plex has matched the title to another show or movie of the provider, the line adds that Plex matched another one and that *Fix Match* in Plex changes it, because the text Tabularr gives Plex follows Plex's own match.

Under that line a table lists where the record you confirmed and what Tabularr knows of the title disagree, laid out as the *Details* table is. It leaves out every row that agrees, and lists the title's name or one of its other names that the record lacks, the year, the episodes and seasons of a series, the runtime and language when they differ, and each ID the title holds that the record lacks or holds another of, each on a row of its own, so a *TVDB ID* that TMDB doesn't have stands out. An ID the provider has no field for on that kind of title gets no row, such as a *TVDB ID* on a TMDB movie, because TMDB's edit page has a field for that ID on a show and none on a movie. Each row ends with *Edit on* the provider, as each candidate has, which opens the part of the provider's edit page that holds that kind of data, as the table below shows. When nothing disagrees, the box says that the provider agrees with everything Tabularr knows of the title. When the provider's record could not be read, as when TMDB does not answer, the box says so under that line and names the provider and the reason, such as "TMDB did not answer, so its record could not be compared with this title.", because the match is confirmed all the same and only the comparison is missing. Tabularr never changes anything on the provider's site itself.

| Row | TMDB opens | TVDB opens |
|---|---|---|
| *Title* and *Other Name* | The section of alternative titles | The record's translations |
| *Year*, *Runtime*, and *Language* | The section of primary facts | The record's edit page |
| *Episodes* | The section of seasons | The series' seasons |
| *Seasons* | The section of episode groups | The series' seasons |
| An ID, such as *TVDB ID* | The section of external IDs | The record's edit page |

TMDB and TVDB ask you to sign in before you edit, and both open in a new tab.

A candidate found by an older version shows no table until its title is searched again. *Search Match* with an empty search scores it again right away.

A *Missing* view marks each title, above its name, with why it has no match.

| Mark | Means |
|---|---|
| *With Candidates* | The search found candidates too close to tell apart, listed under the title, and the title waits on *With Candidates* of *Title: No Match* too |
| *No Candidates* | The search found nothing for the folder's name, and the title waits on *No Candidates* of *Title: No Match* too |
| *Not on* the provider | You marked the title as not on it. *Clear Decision* forgets that |
| *Confirmed* or *Fetch Pending* | A match is chosen, and the next update fetches it |
| *Record Gone* | You confirmed a match, and the provider answered that it no longer has that record. A line under the title says so. Tabularr keeps your match, so use *Search Match* to choose another |
| *Fetch Failed* | The provider did not answer for the title's ID, and the next scan asks again |
| *Not Searched* | The search is still waiting for the apps that cover the title to answer |

*Search Missing* on a *Missing* view asks that provider about the titles it is missing in every library, without reading your disks or asking any other app. It fetches each title that already has the provider's ID, and searches by name for each title no source has an ID for, once the apps that cover it have answered. A title searched before is only searched again when something the search uses has changed, such as its folder name, so use *Search Match* for one you want searched now. It runs as {task:2522e26c} or {task:92a9f0b3} in the task list, and the counts update when it ends. {task:df67aee3} does the same for every provider each time it runs.

While a view lists TVDB's candidates, a line under the view's description says "Candidates from TVDB" and links to TVDB.com, as TVDB's terms ask. The *Metadata Matches* dialog has the same line.

| Action | Does |
|---|---|
| *Confirm* | Matches the title to that candidate. Every later update keeps your choice |
| *Search Match* | Searches the provider again with what you type, and lists what it finds with a *Confirm* on each. It doesn't match anything until you choose *Confirm* |
| *Mark as Not on* the provider, such as Mark as Not on TMDB | Records that the provider doesn't have the title, after you confirm it. Its fields and credits from every connection of that provider are cleared, and it isn't searched or fetched again until its folder name changes or you choose *Clear Decision*, even when Sonarr, Radarr, or an NFO file gives it that provider's ID. The ID Sonarr or Radarr holds still shows at the top of the media panel, labeled as theirs, such as “Sonarr's TMDB” |
| *Hide* | Moves the title to *Hidden*. *Unhide* there brings it back |

A right click on a title's heading opens its buttons in a menu at the mouse, such as *Details*, *Mark as Not on* the provider, and *Hide*, and on *Title: Moved* and the views of *Episode Matching* and *Media Server Matching* the buttons of those rows. The menu ends with *Copy Folder Path*, which copies the title's folder, and both folders of a moved title, one a line, as the server spells them. The menu offers no *Copy Full Path*, because every path this page lists is a folder, so it would copy the same text. When *Client Path Translation* names client mounts, *Copy Folder Path* follows again under a heading that names your computer, and copies the folders as your computer reaches them. The Menu key or Shift+F10 on a button of the row opens the menu under the row, the arrow keys move through it, and Escape closes it and returns to the button. A right click on a link, a field, or text you selected, or with Shift held, opens the browser's own menu.

Just under the *Search Match* field, *Try searching for:* lists each other name Tabularr has for the title, such as the names Sonarr or Radarr gives it in other languages, with space between them and a faint background under the pointer. Choosing a name fills the field with it and searches at once.

*Search Match* takes any of these:

- a name with or without a year, such as `Heat (1995)`
- an ID, such as `949`
- the address of the title's page on that provider, such as `https://www.themoviedb.org/movie/949` or `https://thetvdb.com/series/black-rider`

An empty search uses the folder's own name and year. When the provider gives no answer, the row shows a line that says why, such as that no answer arrived or that the provider had too many requests, so search again a moment later. *Nothing found* means the provider answered and holds no such title. While Tabularr waits for the provider, the *Search Match* button shows a spinner, and pressing it again does nothing until the answer or the reason for no answer arrives.

Every action except *Hide* and *Unhide* runs {task:2522e26c} or {task:92a9f0b3} on the title's folder in the background, so the title's fields change when it ends. The row then says what happened. The *Matches* list, the view's count, and the pages update at once, as the top bar does, and again when a scan ends. They also follow at once when a change to {setting:metadata.match_titles}, or to *Shows Another Episode* or *Not Matched* on {page:Settings.Metadata}, is saved in another tab. The other rows stay where they are until you change the view, the type, or the page. In every other tab that shows the view, the title's box leaves the list as soon as you decide, so it never waits there for a second decision. A *Confirm* of the match a title already has, such as from a box that another tab or a second click left open, changes nothing and sends nothing to the provider or the media server again, and the row says that the match was already confirmed.

## Titles a provider has matched

A *Matched* view, such as *Title: Matched TMDB*, lists every movie and series that provider has a match for, so you can find a title the search matched to the wrong record and change it. A title you confirm on another view lands here. The view's heading carries a check, and each title says *Matched* with a check above its name, or *Confirmed* when you chose the match yourself, and shows the provider's ID it is matched to.

*Details* on a title, or the *Details* switch for every title, opens a table whose first column holds what Tabularr knows of the title from its name, its year, and its files, and whose next columns hold what the TVDB record and the TMDB record say, one column each. Its rows are the title, the year, a series' seasons and episodes, the runtime, the original language, and *IDs on Other Sites*, with the site's name before each ID a link to that site. Its columns have the widths of a candidate's table, so they stand at the same place for every title. A value that differs from Tabularr's stands out a little brighter. When Tabularr holds a record of the title from only one of the two providers, the table shows that record alone, and a line under it says which provider Tabularr holds no record from, such as “Tabularr holds no TMDB record of this title.” The provider may still list the title under an ID that Tabularr has not matched. TMDB holds no runtime for many long series, so for such a series the runtime is the median runtime of the episodes Tabularr keeps of it, and the cell says so, such as “45m, the median of its episodes”.

The first column's heading names the source that gave the most of the title's details, such as “In Tabularr (from Sonarr)”, the same source the title's *Metadata* line names first. Pointing at the heading lists how many details each source gave, such as “Sonarr gave 10 of this title's details, Plex 2, and TMDB 1”. The seasons, the runtime, and the language come from your files, and pointing at the name of their row says so. A title that hasn't been scanned since Tabularr began counting its sources keeps the heading *In Tabularr*. A candidate's table and the table of a confirmed match head the column the same way.

The title is matched already, so what changes its match waits behind *Rematch*. *Rematch* opens the candidates the search kept, each with its *Confirm* and its *Details*, *Mark as Not on* the provider, and *Search Match* to find another record. *Clear Decision* stands beside *Rematch* when you chose the match yourself, and forgets your choice so the next update matches the title again. A title you mark as not on the provider leaves the view and is listed under that provider's *Missing* view. The view has no *Hide*, because nothing in it waits for you.

The search field finds any title in the view by its name, year, folder name, or ID, so `alien`, `1979`, a word of the folder's name, or `tmdb-348` finds the title whatever its match is.

Nothing in a *Matched* view waits for you, so its count in the *Matches* list is gray, and neither the overview's cards nor *Matches* in the top bar count it.

## Titles found at a new folder

A move between two drives copies every file to the new folder and then deletes the old one. Sonarr and Radarr move a show or film this way when its new root folder is on another drive. A scan that runs while the copy is under way finds both folders full, so it adds a second title for the new folder. Once the old files are gone, the first title has none of its files left, only your tags and its Sonarr or Radarr details, and the second title has the files.

<!-- fold What is a root folder? -->
A root folder is the top folder Sonarr or Radarr keeps your shows or films in, such as `/media/TV`. Changing a show's root folder in Sonarr moves its folder there. When both folders are on one drive the move is a rename and takes a moment. When they are on different drives, the files are copied and then deleted, which can take minutes for a large show.
<!-- /fold -->

*Title: Moved* lists such a pair once:

- none of the first title's files are left
- the last of them went missing or moved, rather than being deleted by you
- the second title has the same folder name and the same TVDB, TMDB, or MusicBrainz ID

It lists the same pair when you removed the first title's library or library path and a later scan found its folder at another place, so a library you removed and added again at a new folder keeps its tags by *Keep as One Title*. A title that was already in another library before you removed the first one is a second copy, and isn't listed, unless every file of the first title was found at that title's folder while the first title's own folder showed nothing. Then you moved the files and added the new folder before you removed the old one, so the pair is listed once you remove the old library or library path. It also lists a folder you renamed yourself: a scan that finds every file of a title moved to one new folder lists the pair whatever the two names are, when the new folder holds only those files and no ID that differs. A show renamed as it moved isn't listed when Sonarr or Radarr lists it at the new folder, because Tabularr moves it by itself. Each pair shows:

- the first title's poster and name
- its old folder
- the folder that has the files now
- how many files each title has
- the first title's tags and apps

| Action | Does |
|---|---|
| *Keep as One Title* | Moves the first title to the new folder with its tags, matches, and file history. Each file in the new folder joins the first title's episode, track, or film, so its history runs from the old file to the new one. The first title also takes over from the second the tags you added by hand, the app tags you hid, the rule tags you removed from it by hand, so they stay off, its kept folder name, and its metadata provider choices. The second title is removed, and {task:df67aee3} reads the folder again in the background. It runs as {task:7c4ee5d0}, which waits for any scan that is running |
| *Keep Both* | Keeps both titles as they are and stops listing the pair |

Nothing changes until you choose. A pair leaves the list by itself if a file of the first title comes back. When a scan is running, *Keep as One Title* says which scan it is waiting for, and the pair stays listed until the task has run.

## How a title gets matched by name

Matching by name runs while {setting:metadata.match_titles} on {page:Settings.Metadata} is on, which it is unless you turned it off there or on the Features step of {page:Setup}. While it is off, no scan searches TVDB or TMDB by name, and the titles it would have searched wait until it is on again.

TMDB and TVDB fill in a title's fields once Tabularr knows the title's ID on their site. Most titles get that ID from Sonarr, Radarr, a media server, or the folder name. When none of them has one, {task:bb3ab062} searches the provider by the folder's name and year when it finds the title, and {task:df67aee3} and {task:46b98506} search every title that is still unmatched. The same scan also searches a title whose ID the provider no longer has, or whose ID leads to a page about a different title.

The search waits until every media manager and media server that covers the title has answered, because one of them may still supply the ID. A library only Plex covers waits for Plex, and the next scan searches the title once Plex has it. If a media server scans its library twice without listing the title, that counts as an answer that it doesn't have it, so the title is searched by name then. So is a title still waiting after 14 days.

Each candidate the provider returns is scored against your files: the name, the year, the number of seasons and episodes, the runtime, and the audio languages, and also the place the provider gave the candidate in its own answer. A clear winner is matched at once. A title whose candidates are too close to call waits under *Title: No Match* in {page:ReviewMatches}, on *With Candidates*, with its best three. A title the search finds nothing for is recorded as not found, and waits on *No Candidates* of *Title: No Match* when its kind needs that provider.

Each of those signals gets a percentage of its own, which the *Details* table shows beside the candidate's value, and the candidate's score is the weighted mean of them, so some signals count for more than others:

| Signal | How much it counts | How it is scored |
|---|---|---|
| Name | 45% | How close the candidate's name, or one of its other names, is to the folder's name |
| Year | 20% | 100% for the same year, 60% for one year off, and 0% for any other year |
| Seasons and episodes | 10% | For each season in your files, 100% when the provider lists at least as many episodes for it, the share it lists when it lists fewer, and 0% when it has no such season, then the mean over your seasons |
| Runtime | 10% | 100% while your files' runtime is within 5% of the provider's, falling in a straight line to 0% at 25% off |
| Audio language | 10% | 100% when an audio track of your files speaks the candidate's original language, and 0% when none does |
| The provider's order | 5% | 100% for the provider's first answer, 50% for its second, 33% for its third, and so on |

A signal that has no value on either side is left out with its weight, so it neither helps nor hurts. A movie has no seasons, so its candidates never list a Seasons signal. A movie whose files name no audio language is scored on the other five signals, and a candidate's seasons and runtime count only when Tabularr read its details, which it does for the three candidates that score highest on the rest. For example, a candidate whose name scores 92%, whose year is one year off, and which the provider answered first, with nothing else known, scores 45 × 92% + 20 × 60% + 5 × 100% out of 70, which is 83%.

<!-- fold What is a weighted mean? -->
A plain mean adds the percentages and divides by how many there are, so every signal counts the same. A weighted mean first multiplies each percentage by how much its signal counts, adds those, and divides by the sum of the weights that were used. The name counts 45 and the provider's order counts 5, so a name that matches moves the score nine times as far as a first place in the provider's answer.
<!-- /fold -->

A candidate is a clear winner, and is matched without you, only when all three of these hold:

- Its score is at least 85%.
- Its score is at least 10 points above the second candidate's. A candidate that is the only one leads by its whole score.
- Its name scores at least 90%, whatever its score. Another title of a similar name can match the year, the runtime, and the seasons as well, and only the name tells the two apart, so a candidate whose name is not close waits for you even with a high score.

A clear winner also needs a name close to the folder's. A candidate whose name has the same words in another order, such as “Man Bites Dog” for a folder named `Dog Bites Man (1992)`, waits for you, because one word moved can name another title. Two parts of the name swapped around a colon, as in “Jason Lives: Friday the 13th Part VI”, and two neighboring words swapped still match. A candidate found only once a country tag such as `(US)` was cut from the folder's name waits for you too, unless its name is exactly the rest, because the tag is often what tells two shows of the same name apart.

A folder name Sonarr shortened to fit its limit, such as `Campfire Cooking in Another World with My Absur... (2023)`, is searched by the part before the dots, and each candidate's name is compared with just that much of it. A name that finds nothing is searched again in other forms, such as with `and` written as `&`.

A title is only searched again when something the search uses changes, such as its folder name or its files, or when a Tabularr update changes how the search scores. If the provider didn't send a title's details because a request timed out, the next scan searches it again instead of scoring it on its name alone.

## In the media panel

The *Metadata Matches* dialog shows each provider's match for a movie or a series: matched, and how; waiting for review, with its candidates; not found; or not on the provider. To open it, choose *Metadata Matches…* under *Edit* in the title commands, the three dots on [the media panel](the-detail-panel.md)'s band, or right-click one of the title's rows and choose it under *Edit*. *Metadata Matches…* beside the TVDB and TMDB switches on the panel's *Overview* tab opens it too, and each of those switches shows *Matched* while that provider has a match for the title. It also says if you hid the title from this page. *Search Match* and the other actions work there too, so you can fix a wrong match the search accepted. Its candidates show their score, *Edit on* the provider, *Try searching for:*, and the double chevron that opens their *Details*, as the page does, and after *Confirm* the dialog lists where the record and the title disagree in the same table, with *Edit on* the provider on each row. *Clear Decision* forgets a match you confirmed or a title you marked as not on the provider, and the next {task:df67aee3} matches it again.

A provider that matched the title by searching its name, which the dialog shows as “Matched to TMDB ID 1234 by Search, scored 91%,” has a *Confirm* button beside its name. *Confirm* makes that match your own, as *Confirm* on a candidate of *Search Match* does, and the provider then says “You confirmed TMDB ID 1234.” Until you confirm it, the rename tasks and the tasks that write NFO and artwork files leave the title's files as they are, and they work on them again once the provider has fetched the title, which it does in the background after *Confirm*.

When the provider answers that it no longer has the record of a match you confirmed, as after it merged two records or deleted one, the *Metadata Matches* dialog marks that provider *Record Gone* and says, for example, “TMDB no longer has this record. Use Search Match to choose another.” The provider's source on the *Sources* tab shows the same line, and so does the title's row in {page:ReviewMatches}. Tabularr keeps your match and changes nothing by itself, because only you choose the record that replaces it. A request that got no answer, such as when the provider is down or refuses the key, says nothing of the kind, and the line goes away once the provider has the record again.

## Find titles by their match

*Match State* in the filter builder finds titles by their match, as [Find titles by their match](filters.md#find-titles-by-their-match) describes. A filter for *Review* lists every title waiting on that provider, in the table, and unlike *With Candidates* of *Title: No Match* it also includes the titles you hid and those of a kind the provider isn't required for.
