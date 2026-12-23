---
title: Tabularr Metadata Provider
description: The Tabularr Metadata Provider fills in what Plex leaves empty, such as the name and summary of an episode that Plex calls Episode 18. This guide says what it fixes and what it never changes, and it takes you through turning it on, checking it, and turning it off again.
order: 7
covers:
  - src/Web/Views/partials/settings/metadata/plex-provider-rows.php
  - src/Web/Views/partials/settings/metadata/plex-provider-dialog.php
  - src/Web/Views/partials/settings/metadata/plex-provider-libraries.php
  - src/Web/PlexProvider/PlexProviderStatus.php
  - src/Web/PlexProvider/PlexProviderDocuments.php
  - src/Connections/Plex/ProviderSetup
  - src/Web/Views/partials/settings/metadata/plex-provider-requests.php
  - src/Web/Views/partials/settings/metadata/plex-provider-turn-on.php
  - src/MediaServer/ProviderSetup
  - src/MediaServer/Health/ProviderPrimaryHealthCheck.php
  - setting:plex_provider.enabled
help:
  - dialog:plex-provider-turn-on#turn-on-the-tabularr-metadata-provider
  - subject:plex-provider-needs#before-you-start
  - subject:plex-agents#how-agents-work
---

Tabularr gives Plex what it shows of your TV shows and movies, from every source it has, except the text that TVDB gave without your own key. Plex keeps asking its own source first and keeps everything it has, so Tabularr fills in only what Plex has none of, such as an episode's title, date, summary, and still image.

<!-- fold What is a metadata provider? -->
A metadata provider is a service that Plex asks what a file is called and what it is about. *Plex Series* is the one Plex runs itself for TV shows, and it looks episodes up on TMDB. *Plex Movie* is its counterpart for movies. Plex Media Server 1.43.0 and newer can ask other providers too, one after another, and Plex calls such a provider a custom metadata provider. The *Tabularr Metadata Provider* is Tabularr's own custom metadata provider for Plex.
<!-- /fold -->

Plex calls this feature experimental, so it may change in a later version of Plex. Tabularr marks its section and its dialogs Experimental, and asks before you can turn the *Tabularr Metadata Provider* on. *Plex Series*, or *Plex Movie* for a library of movies, has to stay the primary provider of the agent that your libraries use. [How agents work](#how-agents-work) shows on four examples what each other way of putting Tabularr into an agent changes.

## What it fixes

When an episode in TMDB counts as two episodes in TVDB, Sonarr names the two files in TVDB's numbers, such as S10E17 and S10E18. *Plex Series* finds S10E17 on TMDB and gives it the episode's name, but TMDB has no episode 18 in that season, so Plex calls the second file Episode 18 and leaves it empty.

Once Tabularr answers Plex, a refresh gives each such episode its name, its date, and its summary. In a library with Friends and Lost, these four episodes were empty in Plex, and after the refresh they read as follows.

| Episode | Before | After |
|---|---|---|
| Friends S04E24 | Episode 24 | The One with Ross's Wedding (2) |
| Friends S10E18 | Episode 18 | The Last One (2) |
| Lost S04E14 | Episode 14 | There's No Place Like Home (3) |
| Lost S06E18 | Episode 18 | The End (2) |

The episodes that Plex matches by itself keep the names, the summaries, and the dates that *Plex Series* gives them.

## What Tabularr gives Plex

Tabularr gives Plex text and an episode's still image, and nothing else. The text of each field is the same as what is shown in Tabularr's user interface. Tabularr picks it from your connections in the order that {page:Settings.Metadata} sets, or in the title's own choices, and the sources are Sonarr, Radarr, Plex, Jellyfin, Emby, TMDB, and TVDB. Plex takes each field from the first source in the agent that has it, so behind *Plex Series* or *Plex Movie* a field of Tabularr's shows only where Plex's own provider has none.

> [!NOTE]
> TVDB lets its text be passed on only when it was read with your own key. When a field that Tabularr shows comes from TVDB without your key, Tabularr sends the same text if another source holds it word for word. Otherwise it sends nothing for that field, and Plex keeps the text it has. *Recent Requests* says how many fields of each answer were left out that way.

Tabularr gives a show and a movie these fields. Where TMDB or TVDB is the source that Tabularr shows for a field, the field is filled from that site's own field in the table.

| Field | From TMDB | From TVDB |
|---|---|---|
| Title | The title in your language | The title in your language |
| Title in the original language, sent only when it differs from the title | The title in the original language | The title in the original language |
| First air date of a show, release date of a movie, and the year | The first air date or the release date | The first air date or the first release |
| Summary | The overview | The overview in your language |
| Tagline | The tagline | The tagline in your language |
| Content rating | The rating of the country you chose on {page:Settings.Metadata} | The rating of the country you chose on {page:Settings.Metadata} |
| Genres | The genres | The genres |
| Studio | A show's first network, or a movie's first production company | A show's network, or a movie's studio |
| Countries | The countries of origin | The country of origin |
| Collection, for a movie | The collection the movie belongs to | Nothing, because TVDB has no collections |
| Runtime | The usual length of a show's episodes, or a movie's runtime | The usual length of a show's episodes, or a movie's runtime |
| Cast, with the characters they play | The cast | The actors |
| Directors, writers, and producers | The crew | The people in those roles |

A season gets its summary and its own name, such as Book One: Water, where the source gives a name that says more than its number. A name like Season 2 or Specials is not passed on, because Plex shows that anyway.

An episode gets its title, air date, and summary from whichever source Tabularr shows them from, TMDB and TVDB included. Its directors, writers, and still image come only from TMDB, because TVDB names no directors or writers of an episode, and Tabularr passes on no picture of TVDB's.

Plex shows a season's own name only while the library's setting Use season titles is on. It is off in a new library, and while it is off Plex calls every season Season N, whatever *Plex Series* or Tabularr names it. To turn it on in Plex:

1. In the library's menu, choose *Manage Library* and then *Edit Library*.
2. Open *Advanced*.
3. Turn on Use season titles, and save the library.

Behind *Plex Series*, Tabularr's text shows only in a field that *Plex Series* leaves empty. *Plex Series* has no tagline for Demon Slayer, for example, so Plex shows Tabularr's, "The love of a brother transcends everything." A show that *Plex Series* knows in full keeps all of its text from *Plex Series*, down to its season names, directors, and writers. *Plex Series* takes season names from TMDB too, so with Use season titles on, the seasons show the same names, such as Unwavering Resolve Arc and Volume 1, with Tabularr or without it.

Plex asks Tabularr only about a show that *Plex Series* matched. A show whose folder name *Plex Series* cannot match keeps names such as Episode 1 and no summary, because Plex never asks Tabularr about it. In the same way, Plex asks only about the seasons that *Plex Series* matched, as [A season stays Season 4](#a-season-stays-season-4-with-episode-1-and-episode-2) explains.

### Still images

An episode's still image is a picture from the episode, which Plex shows on the episode's card. Tabularr gives Plex the address of TMDB's still, and Plex downloads the picture from TMDB itself, the way it does for *Plex Series*, so Plex has to reach TMDB's image server. The still images come from TMDB, which {page:Settings.About} credits. Behind *Plex Series*, Tabularr's still shows only on an episode that *Plex Series* has no still of, such as an episode Plex calls Episode 18.

A picture you chose for an episode in Plex stays through every metadata refresh, because Plex locks a picture you choose. That holds for a picture you uploaded and for one you picked from those Plex offers, whether Tabularr comes behind *Plex Series* or is dragged above it.

## What it never changes

- *Plex Series* or *Plex Movie* stays the primary provider, so it still decides which show a folder is, which episode a file is, and which movie a file is. Tabularr never moves a file to another episode, and it never renames a file.
- What Plex already has stays as it is: titles, summaries, posters, and matches.
- Tabularr sends no picture except TMDB's still image of an episode. It sends no ratings, no IDs, and nothing for music.
- The people Tabularr names are the ones the {page:MediaTable} shows: the cast, the directors, the writers, and the producers of a show or a movie, and the directors and writers of an episode.
- Watched marks, positions, ratings, and locked fields stay as they are, and so does every collection a show or a movie is in. A show or a movie that *Plex Series* or *Plex Movie* gave no collection goes into the collection Tabularr names, which Plex creates in the library when it has none of that name.
- Tabularr answers only about a show, a movie, or an episode it is sure of. One it is unsure of, such as a movie found by its name alone, gets nothing, and Plex leaves it as it was.
- A field you locked in Plex keeps your text through every metadata refresh, even with Tabularr dragged first, such as a summary you wrote for a movie or a title you wrote for an episode.

## When it is worth turning on

Turn it on when Plex shows episodes called Episode 5 or Episode 18 with no summary, and your files are named in TVDB's numbers, as Sonarr names them. [Plex after TVDB](plex-after-thetvdb.md) explains why that happens and how to find those episodes.

Tabularr needs a TVDB connection with an API key of your own for these episodes. TMDB counts them the way Plex does, so a TMDB connection alone has no answer for them. A TVDB connection without your own key tells Tabularr which episodes they are, but Tabularr passes on none of their text, because TVDB allows its text to be passed on only under your own key. [TVDB and TMDB](thetvdb-and-tmdb.md) says where to get a free key and where to enter it.

It is not worth turning on when Plex already matches every episode, because Tabularr only fills in what is empty.

## Before you start

- Plex Media Server 1.43.0 or newer, with libraries of TV shows, of movies, or both.
- A Plex connection in Tabularr. [Plex, Jellyfin, and Emby](plex-jellyfin-and-emby.md) shows how to add one.
- A TVDB connection with an API key of your own, as the section above says.
- {task:92a9f0b3} run with that key, so that Tabularr has TVDB's text for your episodes. Adding a TVDB connection runs it once by itself, and a key you add later needs one more run.
- One episode that Plex calls Episode N, so that you can check the result on it at the end.

TVDB's subscriber PIN, which comes with a paid subscription, is not the API key. Tabularr never asks for it, and the free key from *Dashboard → API Keys* on thetvdb.com works without it.

Run {task:eaed39c0} before you change the agent of a library, in Tabularr or in Plex, so that the watched marks can be put back if something goes wrong.

## Turn on Show Advanced

Open {page:Settings.Metadata} and turn on *Show Advanced* in the page header. The switch shows every advanced setting on all settings pages, and those carry an *Advanced* mark beside their name. *Custom Metadata Provider for Plex* is one of them, at the end of the page.

![The top of Settings → Metadata with Show Advanced turned on in the page header, and the Advanced mark beside a section name](shot:plex-provider-advanced "Show Advanced is in the page header, and each section it shows carries the Advanced mark.")

## Turn on the Tabularr Metadata Provider

Scroll to *Custom Metadata Provider for Plex* at the end of the page and turn on the *Tabularr Metadata Provider*. A dialog opens first and says what can go wrong and what Tabularr needs, under *Requirements* and *TVDB's Episode Titles and Summaries*, and it names a need that this install does not meet yet. Choose *Turn On*. Tabularr then opens an address that Plex can ask at once, without *Save*, and the section shows more rows. *Cancel* leaves the *Tabularr Metadata Provider* off.

![The Custom Metadata Provider for Plex section with the Tabularr Metadata Provider turned off](shot:plex-provider-answer "The section shows only the Tabularr Metadata Provider until you turn it on.")

Anyone who has the whole address can read what it answers without signing in, so its last part is a secret of 43 characters, and Tabularr shows it only when you choose the eye button beside *Address*. [Who can read it](../../manual/reference/tabularr-metadata-provider.md#who-can-read-it) on the reference page says what someone with the address can and cannot do.

A *Left Out* row under the others means that Tabularr leaves some text out, and it says which text and why, such as "TVDB's text, because its connection has no API key of your own." Choose *Add a Key* beside it, enter your key in the dialog that opens, and save it. Then run {task:92a9f0b3}, because only what your own key fetched is passed on, and the row says how many series still wait for that.

## Check the address for Plex

*Address for Plex* is Tabularr's address that Plex connects to. While the field is empty, it is the address you opened this page at, such as `http://192.168.1.20:7676`, which the field shows in gray, and *Address* below it shows the whole address that Plex will ask, ending in the secret part.

![The Custom Metadata Provider for Plex section with the Tabularr Metadata Provider turned on, showing Address for Plex, Address, Plex Libraries, and Last Asked](shot:plex-provider-host "With the Tabularr Metadata Provider on, the section shows the address and the buttons that add it to Plex.")

Leave it empty when Plex runs on the same computer as Tabularr, and you opened the page at an address of that computer. Type another address in the field when Plex reaches Tabularr at another one, and choose *Save* in the page header. *Address*, *Copy*, and *Add to Plex* use the saved address, so save it before you copy the address or add it to Plex.

- Plex runs on another computer: enter the address of the computer that Tabularr runs on, as that other computer reaches it, such as `http://192.168.1.20:7676`, where `192.168.1.20` stands for the address of Tabularr's computer on your network. An address with `localhost` or `127.0.0.1` points to Plex's own computer, so it never reaches Tabularr there.
- Plex runs in a container: `localhost` inside the container is the container itself, so enter the address of the computer that Tabularr runs on, as in the line above. If Tabularr runs in a container on the same Docker network, enter its container name, such as `http://tabularr:7676`.
- You reach Tabularr through a reverse proxy with HTTPS: enter that address. Plex checks the certificate and refuses one it cannot verify, such as one you signed yourself.

<!-- fold What is a container? -->
A container is a program that runs with its own little copy of an operating system, cut off from the rest of the computer, as Plex does when you install it with Docker. It has its own network name and its own `localhost`, so it reaches the computer around it only by that computer's address on the network.
<!-- /fold -->

{page:Settings.Security} applies to the address as well. With *Local Network Only*, only your own network can reach it, which suits a Plex on the same network.

## Allow Changing Library Agents

*Add to Plex* changes the agent of the Plex libraries you check, and a Plex connection may do that only with a permission that is off at first.

1. Open {page:Settings.Connections} and choose the pencil button, *Edit Connection*, in the row of your Plex connection.
2. Scroll down to Plex Permissions and turn on *Allow Changing Library Agents*.
3. Choose *Save Connection*.

![The Plex Permissions of a Plex connection with Allow Changing Library Agents turned on](shot:plex-provider-permission "Allow Changing Library Agents is the third permission of a Plex connection.")

If you would rather Tabularr changed nothing in Plex, leave the permission off and follow [Add it by hand in Plex](#add-it-by-hand-in-plex) instead.

An agent is the list of providers that a Plex library asks. [How agents work](#how-agents-work) explains it.

## Add to Plex

1. Go back to {page:Settings.Metadata} and choose *Add to Plex* in the *Custom Metadata Provider for Plex* section.
2. Check the libraries that should ask Tabularr. The dialog lists each library of TV shows and of movies with its type, its number of shows or movies, and the agent it uses now.
3. Choose *Add to Plex* at the bottom of the dialog.

![The Add to Plex dialog with a list of Plex libraries, one of them checked](shot:plex-provider-add "Add to Plex lists the libraries of TV shows and movies on your Plex server.")

For your libraries of TV shows, Tabularr makes three changes in Plex:

1. It adds itself to Plex as the provider *Tabularr Metadata Provider (TV Shows)*.
2. It adds the agent *Tabularr Metadata Provider (TV Shows)*, with *Plex Series* as its primary provider and the provider *Tabularr Metadata Provider (TV Shows)* behind it.
3. It switches the libraries you checked to that agent.

For a library of movies it does the same with a second provider and a second agent, both named *Tabularr Metadata Provider (Movies)*, with *Plex Movie* as the primary provider, because Plex refuses one provider for both movies and shows behind *Plex Series* or *Plex Movie*. The provider of movies is the same address with `/movies` after it.

Tabularr asks Plex for no metadata refresh of those libraries, because a metadata refresh of a whole library asks every provider again and downloads every image, which is heavy on a large library. A message names the libraries, such as "TV Shows uses the Tabularr Metadata Provider now." Plex asks Tabularr about a title when it next refreshes that title's metadata, as it does for a new title, when you choose *Refresh Metadata* on it, and when you confirm a match on {page:Metadata Matches}. An agent that an earlier Tabularr made under another name, such as Tabularr, Tabularr Series, or Plex and Tabularr, is used and takes the new name in place, so every library on it stays on it, and the message says so, such as "Plex now names the agent Tabularr Metadata Provider (TV Shows)." An agent you renamed keeps your name. An agent that you made yourself and put Tabularr's provider into, beside other providers, is given to the libraries you check only when Plex has no agent under one of Tabularr's names, and it keeps its name.

*Agent* in the dialog shows each library's agent as Plex shows it: *Plex Series*, *Plex Movie*, *Tabularr Metadata Provider (TV Shows)*, *Tabularr Metadata Provider (Movies)*, or an agent you renamed, under its new name. In Plex, you see the same under Manage Library → Edit Library → Advanced in the library's menu, where *Agent* says *Tabularr Metadata Provider (TV Shows)* or *Tabularr Metadata Provider (Movies)* and the scanner stays the one the library had.

Only a library on *Plex Series* or *Plex Movie* can be checked. A library already on Tabularr's agent has its box turned off, with a line that says it does not need to be checked. A library that Plex kept from before its new agents counts as on *Plex Series*, and it takes Tabularr's agent with its episode order, its Plex IDs, its watched marks, and its chosen posters as they were.

A library on another agent cannot be checked, and the dialog names its agent, such as Plex NFO Series, Plex's old TVDB agent, or Personal Media Shows. Moving a library off such an agent makes Plex match every item again, as [A library that moves to another primary provider](#a-library-that-moves-to-another-primary-provider) shows, and the new match can do three things:

- It changes the items' IDs.
- It can take away the posters you chose.
- It can move watched marks from one library to another.

To give such a library Tabularr's agent all the same:

1. Run {task:eaed39c0}.
2. In Plex, move the library to *Plex Series*, or to *Plex Movie* for a library of movies, under Edit Library → Advanced, and let Plex refresh it.
3. Check the library in this dialog.

A library whose agent has Tabularr as its primary provider gets a warning beside it, and one with Tabularr dragged above *Plex Series* or *Plex Movie* a short note. [How agents work](#how-agents-work) says what each means.

When you open the dialog again later, it shows which libraries already use Tabularr's agent, and you can add others the same way.

## Add it by hand in Plex

Use these steps when the connection has no *Allow Changing Library Agents*, or when you would rather make each change yourself. *Add It Manually*, in the *Add to Plex* dialog and beside *Last Asked*, lists them with a copy of the address.

1. Copy the address with the copy button beside *Address* on {page:Settings.Metadata}.
2. In Plex, open *Settings → Metadata Agents*, choose *Add Provider*, and paste the address into URL. Plex Media Server 1.43.0 and newer has this page. The provider shows in Plex as *Tabularr Metadata Provider (TV Shows)*. For libraries of movies, add a second provider the same way, with `/movies` typed after the address, which shows as *Tabularr Metadata Provider (Movies)*.
3. On the same page, choose *Add Agent* and type *Tabularr Metadata Provider (TV Shows)* into *Title*. Choose *Plex Series* as its *Primary metadata provider*, and add *Tabularr Metadata Provider (TV Shows)* under *Additional Providers*. For libraries of movies, add a second agent named *Tabularr Metadata Provider (Movies)* the same way, with *Plex Movie* as its primary provider and *Tabularr Metadata Provider (Movies)* under *Additional Providers*.
4. In the menu of a library, choose *Manage Library* and then *Edit Library*, and open *Advanced*. Set *Agent* to *Tabularr Metadata Provider (TV Shows)*, or to *Tabularr Metadata Provider (Movies)* for a library of movies, and save the library.
5. In the same menu, choose *Manage Library* and then *Refresh All Metadata*. Plex asks a provider only when it refreshes an item, and a scan only finds new files, so a scan alone changes nothing that Plex already has.

When Tabularr's address changes, which *Replace Address* does, Plex has to be given the new one. *Add to Plex* does all of it in one step, and by hand it takes three steps in Plex:

1. Add the provider with the new address on the Metadata Agents page.
2. Edit the agent *Tabularr Metadata Provider (TV Shows)* and add the new provider to it.
3. Remove the provider with the old address from the agent.

The agent *Tabularr Metadata Provider (Movies)* gets the new provider of movies the same way.

Plex keeps the kinds of items a provider answers from the moment it was added. A provider that an earlier Tabularr added for both TV shows and movies cannot go into an agent of movies, and Plex answers that the secondary provider's metadata types are not compatible. Delete that provider under *Settings → Metadata Agents* in Plex, which Plex allows once no agent holds it, and choose *Add to Plex* again.

> [!CAUTION]
> Keep *Plex Series*, or *Plex Movie* for a library of movies, as the primary provider of the agent. Never make Tabularr the primary provider. If you do, Plex matches every item in the library again using Tabularr's IDs, and your chosen posters and the original IMDb, TMDB, and TVDB IDs are gone until you switch the library back.

The names of the pages, buttons, and fields in these steps are the ones that Plex Web's own text uses, in the copy that Plex Media Server carries. These changes give the four episodes of [What it fixes](#what-it-fixes) their names, just as *Add to Plex* does.

## How agents work

<!-- fold What is an agent? -->
An agent is the list of providers a Plex library asks, in an order. Each library uses one agent, which you choose under *Advanced* when you edit the library in Plex. The agent's primary provider is the one it was made with, and Plex keeps it: an edit of the agent can change the order of its list, but not which provider is primary. The primary provider decides which show and which episode each file is, and gives every item its identity in Plex, which Plex calls a GUID. Plex keeps one watched mark, position, and rating for each GUID on the whole server, so two libraries that hold the same show share its marks. The providers after the primary one only fill in text, and the first of them in the list that has a title or a summary gives it.

In Plex's Edit Metadata Agent dialog you can drag the providers into another order. Dragging changes which provider's text wins, and it never changes the primary provider.
<!-- /fold -->

The four ways of putting Tabularr into an agent below are shown on a Plex server with two libraries that both hold Firefly, and a library with Cowboy Bebop.

### The agent Add to Plex makes

*Plex Series* is the primary provider and Tabularr comes after it. Plex matches nothing again, and every title, summary, poster, ID, and watched mark stays. Tabularr's text shows only where *Plex Series* has none, such as the four episodes in [What it fixes](#what-it-fixes) and the tagline of Demon Slayer in [What Tabularr gives Plex](#what-tabularr-gives-plex).

### The same agent with Tabularr dragged above Plex Series or Plex Movie

Plex matches nothing again, so these stay as they were:

- Every Plex ID and GUID.
- Every watched mark, position, and rating.
- The posters you chose, and the collections.

Only the text changes, and Tabularr's text takes the place of the text of *Plex Series*:

- Every show and every episode takes Tabularr's title and summary.
- A show takes Tabularr's tagline.
- An episode takes Tabularr's directors and writers, such as the four writers TMDB names for Westworld's second episode, where *Plex Series* names two.
- A season takes Tabularr's name, while Use season titles is on.

Moved back behind *Plex Series* and refreshed, every show, season, and episode has the text of *Plex Series* again. The dialog's note says the same beside such a library.

With Tabularr dragged above *Plex Series*, Tabularr's still images replace those of *Plex Series* for every episode that Tabularr has a still of, which is every episode Tabularr is sure of and TMDB has a still for, because Plex takes each picture from the first provider that has one. A picture you chose yourself stays, as [Still images](#still-images) says.

Movies behave the same with Tabularr dragged above *Plex Movie*. Take a Tabularr where TMDB and TVDB come first on {page:Settings.Metadata}, and whose TVDB connection has no key of your own:

- Arrival takes TMDB's summary from Tabularr, and Inception takes TMDB's release date.
- Arrival's studio and genres come from TVDB without your key, so Tabularr leaves both out, and Plex keeps those of *Plex Movie*.
- A summary or a title that you wrote and locked in Plex keeps your text.
- Watched marks, ratings, and the posters you chose stay.

With the agents taken away and the libraries refreshed, every movie has the text of *Plex Movie* again.

Tabularr sends Plex's own text back to Plex when Plex itself is the source Tabularr shows. Plex ranks above TMDB and TVDB on {page:Settings.Metadata} at first, so a field that Plex's connection holds is sent as Plex's text, and nothing changes in Plex even with Tabularr dragged first. Put TMDB or TVDB above Plex there, or give a title its own choices, to make Plex show their text.

### A new agent with Tabularr as its primary provider

Plex matches every show and episode again under Tabularr's IDs, which is why you should never make such an agent:

- The IMDb, TMDB, and TVDB IDs of the items are gone at the first refresh.
- The posters you chose are gone, and Plex offers no poster at all for the shows.
- The Plex IDs, the watched marks, the positions, the ratings, and the collections stay in that library.
- The same Firefly in the second library, still on *Plex Series*, shows no watched marks, no positions, and no ratings while the first library has Tabularr as its primary provider, because the marks have moved to Tabularr's GUIDs.
- Moving the library back to an agent with *Plex Series* as its primary provider and refreshing it brings back the marks of both libraries, and every GUID, ID, title, summary, and chosen poster.
- Plays made in the second library meanwhile are added to the old ones, so a play count becomes the sum of both.

Tabularr warns about such a library on {page:Settings.Status}, on {page:Settings.Events}, and beside the library in the *Add to Plex* dialog. A library of movies on an agent with Tabularr as its primary provider gets the same warning. {task:56b77da5} waits while any library has Tabularr as its primary provider, because a restore made then doubles every play count once the library moves back. {task:56b77da5} with *Clear Marks Not in the Save* turned on lowers every count back to the save's, so it is the repair for doubled counts.

### A library that moves to another primary provider

Take a library of Firefly with NFO files that moves from Plex NFO Series to *Plex Series* and back, beside a second library with the same Firefly on *Plex Series*.

- On *Plex Series*, every item takes the GUID, the title, and the summary of *Plex Series*. Plex then merges the two libraries' marks for each episode: a play count becomes the sum of both, and a position and a rating come from the library that moved. Its chosen posters show as not chosen.
- Moved back to Plex NFO Series, the library takes its own GUIDs and its chosen posters back and keeps every merged mark. The second library's Firefly is left with no watched mark, no position, and no rating at all.
- {task:56b77da5} of the save made before the moves puts the second library's marks back exactly as they were.

This page does not cover these, because Plex has not said how they behave with a custom metadata provider:

- What plex.tv does with marks under Tabularr's GUIDs, such as the sync of watch state between servers, the watchlist, and Discover.
- Home users and friends.
- The posters of *Plex Series* behind an agent with Tabularr as its primary provider.
- Plex NFO Series with NFO files that carry only TMDB's or IMDb's ID.
- Plex on Windows or macOS.

## Check one episode

1. In Plex, open the show of the episode that was called Episode N.
2. Choose *Refresh Metadata* from the show's menu.
3. Open the episode. It now has its name, its date, and a summary.

You do not need to refresh a show or a movie in Plex after you choose its match on {page:ReviewMatches}. When you confirm a candidate there, Tabularr fetches the title from TMDB or TVDB and then asks each Plex that takes the title's text from Tabularr to refresh it, and the line after *Confirm* says so. When that Plex has matched the title to another show or movie, the line says that too, because Tabularr's text follows the match Plex holds, so choose *Fix Match* in the show's or the movie's menu in Plex to change it.

In Tabularr, *Last Asked* on {page:Settings.Metadata} first says how many seasons Tabularr has answered with text since the address was made, such as "Tabularr has answered 16 seasons since this address was made.", and then says for each Plex server when it asked last, such as "Plex on Attic asked on 2026-11-28 09:18:05." Open the page again to see the newest answer.

*Show Recent Requests* beside it opens *Recent Requests*, which starts closed, and *Hide Recent Requests* closes it again. The list shows what each Plex server asked in the last seven days, newest first, and each row holds these:

- The time and the server.
- What Plex asked for.
- *Name or ID*, the name Plex asked for, or the ID it asked by when it gave no name. Plex sends a name when it asks for a match and an ID when it asks for an item it matched before, so this shows what Plex wanted even when Tabularr does not have it. An item that Tabularr gave Plex reads as its kind and numbers, such as "Show 12, Season 3, Episode 4".
- The show, the movie, or the episode, by its title in Tabularr. A file of several episodes is listed with each of them, such as S02E18-E19.
- What Tabularr answered, or why it answered nothing, such as that TVDB's text needs a key of your own.

An answer that left fields out says how many, such as "Answered with 1 item. 2 fields were left out, because TVDB's text needs a key of your own in the TVDB connection." Choose a server or an answer above the list to see only those. The list keeps no address and no token.

In the {page:MediaTable}, the column template *Tabularr Metadata Provider* shows the fields Tabularr sends of each show or movie and the *Not Sent by Tabularr* columns of the Plex groups, which name each field that Tabularr shows and leaves out. Point at a cell to read why.

Tabularr knows each Plex that it has a connection to, and lists its requests under that connection's name, such as Plex on Attic. Choosing that name in the server list above the list shows only that Plex's requests. Tabularr knows a Plex in one of these ways:

- By the network address its requests come from, which is the address the connection names.
- By the ID each Plex sends with its requests, when two of your Plex servers run on one machine and so share one address.
- By that ID as well, when Plex runs in a container on Docker's own network on the computer that runs Tabularr, so its requests come from an address the connection does not name. Tabularr learns the ID once saving the connection or a sync has recorded it.
- By the address its name stands for, when the connection names the computer by a name. Tabularr looks the name up in the background, so a Plex whose connection you saved a moment ago is known within a few seconds.

A request from any other address is listed under the name it gave and says that it did not come from the address of a Plex connection. If your own Plex's requests say that, Tabularr reaches Plex at another address than the one Plex's requests come from, for example when Plex reaches Tabularr through a reverse proxy that is not listed under {setting:security_trusted_proxies} on {page:Settings.Security}. Tabularr still answers them, but they share the allowance described under [How long it takes](#how-long-it-takes) with every other caller.

## How long it takes

Plex asks Tabularr when it refreshes a show or a movie, and when it adds one to a library. Tabularr answers each request within 3 seconds, so it does not hold up a refresh for long. A movie costs Plex two requests, one for its extras and one for the movie.

With Plex and Tabularr on the same computer, for example, refreshes take about this long:

- *Refresh Metadata* on one show is done in about 2 seconds.
- *Refresh All Metadata* on a library of 24 shows is done within 15 seconds.
- *Refresh All Metadata* of three libraries that hold 255 shows together sends Tabularr about 1,000 requests, over 25 to 61 seconds.
- *Refresh Metadata* on one movie, or *Refresh All Metadata* on a library of three movies, keeps Plex busy for about a second.

A library of more shows takes longer, and Plex may still be busy for a while after Tabularr's message.

Plex asks much faster when it refreshes many shows at once, up to about 40 requests a second. Tabularr answers up to 2,000 requests at once and then 100 a second, which covers a refresh of about a thousand shows, and it refuses the rest so that nobody can flood it.

- Each Plex that Tabularr has a connection to has this allowance to itself, as long as Tabularr knows its requests as that connection's, as [Check one episode](#check-one-episode) describes, so another program that has the address cannot use up your Plex's allowance.
- A request whose answer holds many episodes counts as one more request for each 25 episodes, because such an answer takes longer to make. Plex asks for one season at a time with its episodes, so a season of fewer than 25 episodes counts as one request.
- Plex does not ask again about an item that Tabularr refused, so that item keeps the text Plex already has until its next refresh. Choose Refresh Metadata in the show's menu to make Plex ask again.

*Recent Requests* lists the first 60 refusals of each minute and says of each that Plex asked faster than Tabularr answers. Choose Too Many Requests above the list to see only those.

## Go back

1. In Plex, choose *Manage Library* and then *Edit Library* in the library's menu, and open *Advanced*. Set *Agent* to *Plex Series*, or to *Plex Movie* for a library of movies, and save the library.
2. Choose *Manage Library* and then *Refresh All Metadata* in the same menu.
3. Once no library uses them, delete the agents *Tabularr Metadata Provider (TV Shows)* and *Tabularr Metadata Provider (Movies)* and the providers of the same names under *Settings → Metadata Agents* in Plex. Plex refuses to delete an agent while a library still uses it.
4. In Tabularr, turn off the *Tabularr Metadata Provider* on {page:Settings.Metadata}.

An episode that Tabularr gave a name and a summary keeps them after the library goes back to *Plex Series* and is refreshed, because Plex keeps text until a source has text of its own. Plex removes Tabularr's identifier from the shows and the episodes.

## When it does not work

### The libraries cannot be checked

The dialog says "Allow Changing Library Agents is off in Tabularr's Plex connection." Turn the permission on as [Allow Changing Library Agents](#allow-changing-library-agents) shows, or add the provider by hand.

A library whose box is grayed out uses another agent, which *Agent* names. The text below the list says why it cannot be checked, and [Add to Plex](#add-to-plex) says what to do in Plex first.

### Status warns that a library has Tabularr as its primary provider

The warning names the library and its Plex server. Its agent makes Plex match every item again under Tabularr's IDs, as [A new agent with Tabularr as its primary provider](#a-new-agent-with-tabularr-as-its-primary-provider) shows. To move it back in Plex:

1. In the library's menu, choose *Manage Library* and then *Edit Library*, and open *Advanced*.
2. Set *Agent* to *Plex Series* or to *Tabularr Metadata Provider (TV Shows)*. For a library of movies, set it to *Plex Movie* or to *Tabularr Metadata Provider (Movies)*.
3. Save the library.

The warning clears the next time Tabularr reads the libraries, at the next sync or when you open *Add to Plex*.

### Restore Watch History waits

The message says "Nothing was restored, because the agent of" a library "has Tabularr as its primary provider." Move the library back to *Plex Series*, or to *Plex Movie* for a library of movies, first, as the section above says, and then run {task:56b77da5} again. A dry run still compares the marks meanwhile.

When the message says "Nothing was restored, because Tabularr could not read the agents of the libraries", Plex did not answer when Tabularr asked for its libraries, so Tabularr could not tell whether one of them has Tabularr as its primary provider. Check that Plex runs and that the connection reaches it, and then run {task:56b77da5} again.

### Play counts doubled

A restore made while a library had Tabularr as its primary provider counts every play again once the library moves back. Run {task:56b77da5} of the same save with *Clear Marks Not in the Save* turned on, which lowers every count back to the save's.

### Plex answered HTTP 400

The message reads "Plex answered HTTP 400. An unknown network error occurred while trying to reach the provider URL." Plex could not reach the address under *Address for Plex*. Enter and save an address that Plex's own computer or container reaches, as [Check the address for Plex](#check-the-address-for-plex) explains, and check that {page:Settings.Security} lets it in. Then choose *Add to Plex* again.

### Plex knows this provider under another host

You changed *Address for Plex* after Plex had the provider, and Plex keeps the address it was given first. Choose *Replace Address*, which makes a new address and stops the old one at once, and then choose *Add to Plex*. Tabularr adds the new address in place of the old one. You can also delete the provider in Plex under *Settings → Metadata Agents* first.

### Last Asked says that Plex has not asked yet

"Plex lists the provider and has not asked yet. Check that it reaches this address." means that Plex has the provider but has not refreshed a library that uses it. Refresh a show, and look again. If it stays, Plex cannot reach the address, as in [Plex answered HTTP 400](#plex-answered-http-400).

### Last Asked says that the requests got no text

"Plex on Attic asked on 2026-11-28 09:18:05, but the 41 requests it made in the last 7 days got no text, most often because Tabularr does not know the file or item Plex asked about." means that Plex reaches Tabularr, and Tabularr has nothing to answer with. The reason is the one that *Recent Requests* gives most often, so choose that answer above the list to see which shows Plex asked about. When the line adds that the first scan of a library has not finished, let that scan finish, and then refresh the show in Plex. Requests for pictures and extras are not counted, because Tabularr gives Plex none.

### The episode is still called Episode 18

- Look for a *Left Out* row in the section. Without your own TVDB key, Tabularr passes on none of TVDB's text, and a series fetched before you added the key needs {task:92a9f0b3} again.
- Tabularr answers only about an episode it is sure of. [Episode orders](../../manual/media-table/episode-orders.md) explains how Tabularr works out which episode a file is, and a series Tabularr found only by its name waits on {page:ReviewMatches} until you confirm it.
- A scan of the library in Plex does not ask again about episodes Plex already has. Refresh the show.

### A season stays Season 4, with Episode 1 and Episode 2

Plex asks Tabularr only about the seasons that *Plex Series* matched. A season that *Plex Series* does not have at all, such as a fourth season of a show that TMDB counts in three, keeps Season 4 as its name, and its episodes are called Episode 1, Episode 2, and so on, with no summary. Plex never asks Tabularr about such a season, even when Tabularr knows every one of its episodes, and none of these makes it ask:

- *Refresh All Metadata* on the library.
- *Refresh Metadata* on the season.
- A new file in another such season.
- Choosing Fix Match on the show.

That is how Plex works, so Tabularr cannot change it. To give such a season its episodes, put it in an order that *Plex Series* has the season in, as [Plex after TVDB](plex-after-thetvdb.md#the-choices) explains. Any of these does it:

- A TMDB episode group that numbers the episodes the way your files are.
- A `.plexmatch` file that names the TMDB episode of each file.
- A show of its own, when TMDB keeps the season as a separate show. Once *Plex Series* matches the season, Tabularr fills in whatever is still empty in it.

### The address has leaked

Whoever has the address can ask Tabularr for the text of your shows, but cannot use up the allowance of a Plex that Tabularr has a connection to or push its requests out of *Recent Requests*. Choose *Replace Address* to stop them. Tabularr asks first, because the old address stops answering at once, and then copies the new address for you. Plex keeps the text it has and keeps asking the old address until you add the new one with *Add to Plex* or by hand, and Tabularr answers each of those requests that the address does not exist. *Last Asked* says "Plex has the old address and keeps asking it." until then.

The [Tabularr Metadata Provider](../../manual/reference/tabularr-metadata-provider.md) reference page has the rest: what Tabularr answers for each kind of question, who can read the address, and its limits.
