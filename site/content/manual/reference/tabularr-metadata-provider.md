---
title: Tabularr Metadata Provider
description: Tabularr can give Plex what it shows of your TV shows and movies, so Plex fills in the text it has none of, such as the title and summary of an episode Plex cannot match. Plex keeps everything it already has.
order: 6
covers:
  - src/Web/PlexProvider
  - src/Web/Controllers/PlexProviderController.php
  - src/Web/Controllers/PlexProviderSettingsController.php
  - src/MetadataProvider/EpisodeText
  - src/Connections/Plex/ProviderSetup
  - src/MediaServer/ProviderSetup
  - src/Web/Views/partials/settings/metadata/section-plex-provider.php
  - src/Web/Views/partials/settings/metadata/plex-provider-rows.php
  - src/Web/Views/partials/settings/metadata/plex-provider-turn-on.php
  - src/MediaTable/Fields/PlexNotSentFields.php
  - web/assets/js/app/settings-plex-provider.js
  - setting:plex_provider.enabled
help:
  - dialog:plex-provider-add
---

Plex shows "Episode 12" with no summary when it can't find an episode with that number. Tabularr often knows which episode the file is, and can answer Plex as a second source behind *Plex Series* for TV shows and behind *Plex Movie* for movies. It answers with what it shows of each show, season, episode, and movie, except the text that TVDB gave without your own key. *Plex Series* and *Plex Movie* stay first and keep every title, summary, picture, and match they have, and Tabularr fills in what is empty.

It is off until you turn it on at the end of {page:Settings.Metadata}, which only shows it while *Show Advanced* in the page header is on. [Tabularr Metadata Provider](../../guides/connections/tabularr-metadata-provider.md) takes you through each step with a picture, and through checking one episode in Plex.

<!-- fold What is a metadata provider? -->
It is the service Plex asks what a file is called and what it is about. *Plex Series* is the one Plex runs itself for TV shows, and *Plex Movie* the one for movies. Plex Media Server 1.43.0 and newer can ask others too, one after another. Plex calls this experimental.
<!-- /fold -->

## What it answers

| Asked for | Answer |
|---|---|
| A series | The title, the date, the summary, the tagline, the content rating, the genres, the studio, the countries, the collection, the runtime, the cast with the characters they play, the directors, the writers, the producers, and the original title where it differs from the title |
| A movie | The same as a series, with the release date as its date. Plex asks the address with `/movies` after it, which Tabularr adds to Plex as a provider of its own |
| A season | Its own name, such as Book One: Water, where the provider gives one that says more than its number, and Season N or Specials otherwise, and its summary. Plex shows a season's name only while Use season titles is on in the library's settings in Plex |
| An episode | The title, the date, the summary, the directors and writers, and TMDB's still image of the episode. TVDB names no directors or writers of an episode, so they come from TMDB, and TVDB's still images are never passed on |
| An episode one provider calls "Episode 12" | The other provider's name, where it has one |
| Season and episode numbers | The numbers your files have, as Sonarr or you named them |
| An episode Tabularr isn't sure of | Nothing. [Episode orders](../media-table/episode-orders.md) explains how Tabularr works out which episode a file is |
| A series or a movie found by its name alone, or whose IDs disagree | Nothing, until you confirm it on {page:ReviewMatches} |
| Another episode order | The same answer. It offers no order of its own |
| A season that *Plex Series* doesn't have at all | Nothing, because Plex never asks. [Tabularr Metadata Provider](../../guides/connections/tabularr-metadata-provider.md#a-season-stays-season-4-with-episode-1-and-episode-2) says what to do |
| Other pictures, ratings, and IDs | Nothing |
| Music | Nothing |

Plex takes from Tabularr only what *Plex Series* or *Plex Movie* leaves empty, as long as Tabularr stands behind it. For example, when *Plex Series* has no tagline for Demon Slayer, Plex shows Tabularr's tagline, and every field that *Plex Series* fills keeps Plex's own text.

An episode's still image is a picture from the episode, which Plex shows on the episode's card. Tabularr gives Plex the address of TMDB's still, and Plex downloads the picture from TMDB itself, the way it does for *Plex Series*. The still images come from TMDB, which {page:Settings.About} credits. A picture you chose for an episode in Plex, by uploading it or by picking one Plex offers, stays through every metadata refresh.

Each field is the one the {page:MediaTable} and the media panel show, which Tabularr picks from Sonarr, Radarr, Plex, Jellyfin, Emby, TMDB, and TVDB in the order of {setting:metadata.source_precedence}, or in the title's own choices, and the providers' text is in {setting:metadata.provider_language}. When Plex is the source Tabularr shows, Tabularr sends Plex its own text back, so put TMDB or TVDB above Plex in that order to make Plex show theirs.

The cast, the directors, the writers, and the producers go to Plex as the {page:MediaTable} shows them, as long as their source may be passed on, the way each field's source must be.

When a library's agent holds Tabularr, Plex shows the text Tabularr sent it, so Tabularr doesn't read that text back from Plex as Plex's own. Every time Tabularr reads Plex, it notes which libraries those are, and in them the fields Tabularr sends and the cast don't count as Plex's. A value whose source is gone, such as TMDB's date of a title you marked Not on TMDB, then leaves the {page:MediaTable}, and Plex drops it at its next refresh. Plex can't say which of its values came from Tabularr, so in those libraries a value *Plex Series* or *Plex Movie* gave for one of those fields doesn't count for Tabularr either. The IDs and the ratings Plex holds still do.

TVDB's text needs your own TVDB API key on its connection, and only what that key fetched is passed on. A field Tabularr shows from TVDB without your key goes to Plex only where another source holds the same text word for word, and otherwise Tabularr sends nothing for it. The section's *Left Out* row says when some text is left out, and *Add a Key* opens that connection on {page:Settings.Connections}. After you add a key, *Get Latest from TVDB* fetches your series with it. In the {page:MediaTable}, the *Not Sent by Tabularr* columns of Plex's groups of a show or a movie, a season, and an episode name the fields Tabularr leaves out, and pointing at a cell says why. The column template *Tabularr Metadata Provider* shows them beside the fields Tabularr sends.

## Who can read it

Plex doesn't sign in, so the address works as the key. It ends in a secret part of 43 characters.

- Someone who has the whole address can read the text Tabularr has for a series, such as its titles, summaries, and the directors and writers of its episodes, only if they also know one of its folder and file names in your library, letter for letter. Nobody can list your library or search it by title.
- Nobody can change anything with it, and it doesn't open any other page of Tabularr.
- The rules under {page:Settings.Security} apply to it. With *Local Network Only*, only your own network can reach it.
- With the switch off, or with a wrong secret part, Tabularr answers as if the page doesn't exist.
- Plex writes the whole address into its own log and shows it under *Settings → Metadata Agents*. Remove it from a Plex log before you post one. A reverse proxy in front of Tabularr may write it into its log too.
- Tabularr never writes it to a log, a backup, a settings file, or a support export, so a Tabularr you move to another computer has a new address.

Use HTTPS if Plex reaches Tabularr over a network you don't trust. Plex checks the certificate and refuses one it can't verify, such as one you signed yourself.

## Add it to Plex

1. Turn on the *Tabularr Metadata Provider*.
2. Check *Address for Plex*. While it is empty, it is the address this page was opened at. If Plex runs elsewhere, such as in a container, enter the address Plex uses to reach Tabularr and choose *Save*. *Address* shows the whole address the saved one makes.
3. Choose *Add to Plex*, check the libraries of TV shows and of movies, and choose *Add to Plex* again. The connection needs *Allow Changing Library Agents*, a permission under Plex Permissions in its dialog that is off at first.

*Add to Plex* then does this:

- It adds Tabularr as the provider *Tabularr Metadata Provider (TV Shows)*, and creates the agent *Tabularr Metadata Provider (TV Shows)* with *Plex Series* as its primary provider and the provider *Tabularr Metadata Provider (TV Shows)* behind it. It checks that order before it touches a library.
- For libraries of movies, it adds a second provider at the address with `/movies` after it and a second agent, both named *Tabularr Metadata Provider (Movies)*, with *Plex Movie* as the primary provider, because Plex refuses one provider of movies and shows behind *Plex Series* or *Plex Movie*.
- An agent an earlier Tabularr made under another name, such as Tabularr, Tabularr Series, or Plex and Tabularr, is found by that name and takes the new name in place, so every library on it stays on it. An agent you renamed keeps your name. An agent of your own that holds Tabularr's provider beside other providers is used only when no agent has one of Tabularr's names.
- The checked libraries switch to the agent of their kind. Plex asks Tabularr about each title at that title's next metadata refresh, because Tabularr asks Plex for no metadata refresh of a whole library.

*Type* and *Agent* in the dialog show each library's kind and its agent as Plex names it. Only a library on *Plex Series* or *Plex Movie* can be checked, a library already on Tabularr's agent has its box turned off, and a library Plex kept from before its new agents counts as on *Plex Series* or *Plex Movie*.

The section and its dialogs are marked Experimental, because Plex calls its custom providers experimental. Turning the *Tabularr Metadata Provider* on opens a dialog first that says what Tabularr needs: Plex Media Server 1.43.0 or newer, a Plex connection with *Allow Changing Library Agents* for *Add to Plex*, an address Plex reaches, and for TVDB's episode titles and summaries a TVDB connection with a key of your own followed by one run of *Get Latest from TVDB*. It says which of these is missing here, and *Cancel* leaves the switch off. The key has to be a v4 API key, and TVDB's subscriber PIN is not the key. Tabularr never asks for it.

Watched marks, positions, ratings, and locked fields stay as they are, and so does every collection a show or a movie is in. Plex puts a show or a movie that *Plex Series* or *Plex Movie* gave no collection into the collection Tabularr names, and creates that collection in the library when it has none of that name. Plex records Tabularr's own name for a series and for a matched episode beside its IDs, and removes it when you switch back.

<!-- fold What is an agent? -->
An agent is the list of sources a Plex library uses, in an order. Its primary provider, the one it was made with, decides which show and episode a file is and gives each item its identity in Plex. The ones after it only fill in text. [How agents work](../../guides/connections/tabularr-metadata-provider.md#how-agents-work) shows what each way of putting Tabularr into an agent changes.
<!-- /fold -->

| Tabularr in the agent | What Tabularr says |
|---|---|
| Behind *Plex Series* or *Plex Movie*, as *Add to Plex* sets it | Nothing |
| Dragged above *Plex Series* or *Plex Movie*, which stays primary | A note beside the library in the dialog: the text that Tabularr sends, and for a library of TV shows the still images of episodes, replace Plex's, and nothing else changes |
| The primary provider of the agent | A warning on {page:Settings.Status}, a row on {page:Settings.Events}, and a warning beside the library in the dialog. *Restore Watch History* waits until the library is back on *Plex Series* or *Plex Movie*, and it also waits when Plex does not answer with its libraries, because Tabularr then cannot tell |

### By hand

*Add It Manually* in the dialog lists them, with a copy of the address.

1. In Plex, open *Settings → Metadata Agents*, choose *Add Provider*, and paste the address into *URL*. For libraries of movies, add a second provider with `/movies` typed after the address.
2. On the same page, choose *Add Agent*, and fill in the agent:
   - Type *Tabularr Metadata Provider (TV Shows)* into *Title*.
   - Choose *Plex Series* as its *Primary metadata provider*.
   - Add *Tabularr Metadata Provider (TV Shows)* under *Additional Providers*.

   For libraries of movies, add a second agent named *Tabularr Metadata Provider (Movies)* with *Plex Movie* as its primary provider and *Tabularr Metadata Provider (Movies)* behind it.
3. Switch each library to the agent:
   1. In the menu of a library, choose *Manage Library* and then *Edit Library*.
   2. Open *Advanced*.
   3. Set *Agent* to *Tabularr Metadata Provider (TV Shows)*, or to *Tabularr Metadata Provider (Movies)* for a library of movies.
   4. Save the library.
4. In the same menu, choose *Manage Library* and then *Refresh All Metadata*. Plex asks a provider only when it refreshes an item, so a scan alone changes nothing.

> [!CAUTION]
> Keep *Plex Series*, or *Plex Movie* for a library of movies, as the primary provider of the agent. Never make Tabularr the primary provider. If you do, Plex matches every item in the library again using Tabularr's IDs, and your chosen posters and the original IMDb, TMDB, and TVDB IDs are gone until you switch the library back. Run *Save Watch History* before you change an agent.

## When it fills in

Plex asks when it adds a series or a movie and when it refreshes one. A scan on its own doesn't ask about what is already there.

- Text Plex got stays until something replaces it, even after you turn the switch off or go back to *Plex Series* or *Plex Movie*.
- A series or a movie Plex adds while Tabularr is off is matched by *Plex Series* or *Plex Movie* as always. *Refresh Metadata* on it later fills in the rest.
- A file Plex finds before Tabularr has scanned it gets no text until the first refresh after that scan.
- A match you confirm on {page:ReviewMatches} asks Plex for a metadata refresh of that title once Tabularr has fetched the new match's details, whatever *Scan Requests* says, so Plex shows the new text without a *Refresh Metadata* by hand.
- A season that *Plex Series* doesn't have at all, such as a fourth season of a show that TMDB counts in three, stays Season 4 with Episode 1, Episode 2, and so on, because Plex never asks Tabularr about it.
- *Last Asked* says first how many seasons Tabularr has answered with text since the address was made, and then names each Plex that asked and when. A Plex that Tabularr has a connection to keeps its line, however many other servers ask after it, from its first request when the request comes from the address its connection names, and otherwise once Tabularr has its ID, which saving the connection or a sync records. When none of a server's requests of the last seven days got text, other than those for pictures and extras, its line is a warning with how many got nothing and the most common reason.
- *Recent Requests* starts closed, and *Show Recent Requests* opens it. It lists each request of the last seven days, newest first, with:

  - the server
  - what Plex asked for, which is the show, the movie, or the episode, by its title in Tabularr, and each episode of a file that holds several
  - *Name or ID*, the name Plex asked for, or the ID it asked by when it gave no name, so a request for something Tabularr does not have still says what it was
  - what Tabularr answered, or why it answered nothing

  An answer that left fields out for TVDB's own key says how many. A request that came from the address of a Plex that Tabularr has a connection to is listed under its connection's name, and any other request under the name it gave, with a note that it did not come from the address of a Plex connection. Two Plex servers on one machine have one address, so Tabularr tells their requests apart by the ID that each Plex sends. It can be filtered by answer and by server, and the servers to choose from are:

  - each connected Plex
  - every other caller
  - the 50 other callers that asked last, each by the name it gave and the first eight characters of its ID, so callers that send no name, or the same name, can be told apart

  Tabularr keeps at most 50,000 requests of each connected Plex and 50,000 of every other caller together, so another caller cannot push a connected Plex's requests out, and *Prune History and Logs* deletes those older than seven days. Of the requests that Tabularr refused because Plex asked too fast, the list keeps the first 60 of each minute. No address, token, or request body is kept.

## Replace the address

*Replace Address* makes a new address and stops the old one working at once. Use it if the address has leaked.

Plex keeps asking the old address, is told each time that the address does not exist, and keeps the text it has. Choose *Add to Plex* again to put the new address in its place, and check the libraries so that Plex asks it right away. By hand, add the new address as a provider, edit the agent, add the new provider, and remove the old one. Plex won't change the address of an existing provider.

## Go back

Edit the library in Plex, choose *Plex Series*, or *Plex Movie* for a library of movies, under *Agent*, and refresh its metadata. The text Tabularr supplied stays until Plex has its own. Delete the agents *Tabularr Metadata Provider (TV Shows)* and *Tabularr Metadata Provider (Movies)* and the providers of the same names under *Settings → Metadata Agents* once no library uses them.

## Limits

| What | Limit |
|---|---|
| Requests | 2,000 at once, then 100 a second, for each Plex that Tabularr has a connection to whose requests come from the address its connection names, or, for a Plex in a container on the computer Tabularr runs on, that sends the ID saving its connection or a sync recorded, and once more for every other caller together, which a Plex that Tabularr reaches at another address shares. A request whose answer holds 25 episodes or more counts as one more for each 25, and a season of fewer counts as one. Plex does not ask again about an item that was refused, so the item keeps Plex's own text until its next refresh |
| A request | 16 KB |
| An answer | 2,000 episodes of a season, 500 seasons, a series list that stops at the season that passes 2,000 episodes, and 8 MB |
| Time | After 3 seconds an answer is sent with whatever it has |

Plex waits for each answer before asking the next question, so a slow answer holds up the whole refresh.

## Pitfalls

### Plex says it cannot reach the provider URL

*Add to Plex* says "Plex answered HTTP 400. An unknown network error occurred while trying to reach the provider URL." Plex asks from its own computer or container. An address with `localhost` points to that computer, not Tabularr. Enter and save an address Plex can reach under *Address for Plex*, and check that {page:Settings.Security} lets it in. When Plex refuses only the provider of movies, the libraries of TV shows you checked still take the agent *Tabularr Metadata Provider (TV Shows)*, the message names them, and the dialog stays open and gives Plex's answer for each library of movies, which stays as it was.

### Add to Plex says the provider is known under another host

The host changed but the address didn't. Plex keeps asking the host it first learned. Choose *Replace Address* and then *Add to Plex*, which gives Plex a new provider.

### Add to Plex says that the metadata types are not compatible

Plex keeps the kinds of items a provider answers from the moment it was added, and a provider an earlier Tabularr added for both TV shows and movies cannot go into an agent of movies. Delete that provider under *Settings → Metadata Agents* in Plex, which Plex allows once no agent holds it, and choose *Add to Plex* again.

### The text is in another language

Tabularr answers in {setting:metadata.provider_language} whatever language the Plex library has.
