---
covers:
  - src/Library/TitleTags
  - src/Connections/Servarr/Tags/ServarrRemoteTagGateway.php
  - src/Connections/Plex/Tags/PlexRemoteTagGateway.php
  - src/Web/Presenters/AppTagWarningPresenter.php
  - task:15411cb5
  - src/Web/Controllers/TitleTagSetController.php
  - web/assets/templates/tag_set
---

# Title tag sync

Title tag sync keeps Sonarr, Radarr, and Lidarr tags, Plex labels, and Jellyfin and Emby tags linked to tags in this library.
Each connection has its own settings and remote catalog.

## Tags and their owners

A tag belongs to a title, `media_titles`, and never to a file, an entry, or a volume. A title
is the durable level: a movie, a series, or an album, which keeps its tags through file
replacement, rename, and rediscovery along the identity chain
[MEDIA_IDENTITY.md](MEDIA_IDENTITY.md) describes. A title tag applies to every file of the title.

| Table | Holds |
|---|---|
| `tags` | The catalog. `id` is what every other table references. `tag_key` is the stable public name in saved presets, URLs, and exports, a slug of the first label with a numeric suffix on a collision, minted once and never derived again, so a rename breaks no consumer. `label_normalized` keeps labels unique without case. |
| `media_title_tags` | One row per title, tag, and owner. `source_kind` is `manual`, `rule`, or `integration`, and `source_key` names the rule or the link. |
| `tag_definitions` | Rules and safety policies, told apart by `kind`. |
| `tag_definition_tags` | The tags a rule assigns or a policy names. |
| `tag_definition_titles` | A rule's per-title exclusions and its queued titles, told apart by `kind`. |

A title carries a tag when any owner holds it. A manual assignment and a rule can hold the
same tag, and when the rule stops matching only its own row goes, so the manual one stays.
The detail panel names each owner, such as Manual, a rule's name, or `Sonarr: anime`.

An Auto Tagging rule matches titles with the filter vocabulary, and decides a title from its files
by `any_file`, `every_file`, or `no_file`. Its `file_extensions`, which `TitleTagFileScope` reads,
name the files the rule looks at as extensions and the extension groups of the Scanning settings,
such as `@video`, and a file outside them is no part of the rule: it neither matches, nor counts
against `every_file`, nor leaves its title undecided. A new rule starts with `@video`, a rule
saved before the field has none, which looks at every file, and the starters about a video's
tracks look at `@video, @disc`, because a disc image holds the same tracks. The rule dialog shows
the choices as one sentence, "Tag a title when any file among its @video files meets the
conditions, and leave the tag on when it stops." A save and a preview refuse a group
the install does not have and a word that is no extension, and a rule that later names a group
someone deleted leaves every title it looks at undecided, with the reason. Its mode is `add_only`, which never removes, or
`maintain`, which also removes its own rows from titles the rule definitely does not match, and
a title that holds only some of the rule's tags is let go of too, as it is after an edit gave the
rule one more tag. A preview counts with the tags a run gives, so it lists what the run does. A
title whose data cannot decide the rule is left as it is, such as one with a file in the rule's
scope that MediaInfo has not read yet when the rule asks about its tracks, and under `no_file`
any title with an unread file in scope, because the unread file may be the one that matches. So is a
title with no live file in scope and a file in scope whose `deleted_reason` is `missing`, because a
drive that is away brings that file back, so a `maintain` rule never removes a tag for a missing
file. `MediaTableTitleTagRuleMatcher` gives such a title its own undecided reason. A file deleted
any other way, such as one moved to the trash, decides as before. A file MediaInfo read
with no track of a kind has none, so it decides a rule on that kind, and so is every title a rule does not
match while a condition of the rule reads a service with no connection or cannot be read. A rule
keeps an output tag that is archived through every save, which the edit dialog, Enable All, and the
On switch all make, but a save adds no archived tag the rule did not already hold. While the tag is
archived the rule neither adds nor removes it, and restoring the tag queues every enabled rule that
gives it, so the next run applies the rule to every title. The Edit Auto Tagging Rule dialog names an archived output tag
under its tag field. An exclusion keeps one rule off one
title, so a chip a person removed does not come back on the next run. A rule whose conditions
cannot be read fails alone. The run names it, ends with errors, and keeps its queued titles for
the first run after it is fixed. A safety policy is
`protect_destructive`, `block_mutation`, or `require_dry_run`. `TitleTagPolicyService` answers
for it at a launch, for each file of a run, and at the moment of a write, and
[TASK_ENGINE.md "Safety policies in a run"](TASK_ENGINE.md#safety-policies-in-a-run) says where
each is asked. A title protects its live files and every other file in its folder.

A user-confirmed purge deletes a title's `tag_definition_titles`, `media_title_tags`, and
`tag_owed_pushes` rows before the title, because each references `media_titles` with no cascade.
A tag never blocks a purge. A scan, a missing file, and an orphaned-file purge leave tag rows
alone.

## Identity and catalog

A tag here is identified by `tags.id`. Its label can change without changing its group,
assignments, or app links. Each app link identifies one connection and one remote tag. Sonarr,
Radarr, and Lidarr use that connection's numeric tag ID. Plex, Jellyfin, and Emby use the tag's
name without case. One remote tag can have one link on a connection, and several connections can
link to the same tag here. Plex, Jellyfin, and Emby each tag a movie, a series, and a music
album, and a music title here is an album, so a media server's link reads and writes the album's
own label or tag, Plex's type 9 album and Jellyfin's and Emby's MusicAlbum, and never its artist's.
Two albums of one artist keep their own tags there, unlike Lidarr, which tags only artists, as
"Save and results" below says, and they keep them when the tag is linked to Lidarr too, as "Lidarr
and the albums of an artist" below says. A media server's music library and its video libraries can be one
connection or separate ones, and each connection reaches the albums of the libraries it serves.

A Sonarr, Radarr, or Lidarr link keeps the name its remote tag had when the link was made, in
`tag_mappings.remote_name`. When the app's catalog shows another name for that ID, or no longer
has the ID at all, the link is held, as "Held links" below describes. A link made to a tag the
app does not have yet is keyed by its proposed name until the first push. That push creates or
finds the tag and stores its number and the name the app stored, in one transaction that refuses
a number another link on the connection already holds. `ServarrTagKey` stores a proposed name of
digits alone as `name:` followed by the digits, so an app tag named `7` is never read as tag
number 7. A link of a media server, Plex, Jellyfin, or Emby, keeps its tag's current name,
because the server keys a tag by its name. A rename
there or here leaves the tag's label here alone. The tag catalog holds a title count
for each remote tag. It counts distinct titles in this library whose Servarr or media server
satellite data carries the tag, rather than every title on the remote server. Servarr's
catalog and membership come from `/tag/detail`, and an answer that lists a tag without the IDs of
its items is refused as a failed read, because it would otherwise read as a tag no title carries. Plex's label catalog comes from
`/library/tags?type=11`, Jellyfin's and Emby's tag catalog from `/Tags`, and a media server's
membership comes from its last sync. Plex's album listing carries no labels, so a full sync of a
music section reads the label catalog, asks the section which albums carry any of its labels with
`label=` and a comma list of label keys, which Plex reads as "any of", and reads only those albums'
full metadata for their labels. A section whose albums carry no label costs two requests. When
one of the reads fails, the albums keep the labels their rows hold and the sync counts a failed
read, so its result says so and the next sync reads the section again rather than skipping it as
unchanged. A labeled album that the metadata read leaves out keeps its labels too. A Plex connection
requires an API key in the app even if its server accepts requests without one.

### Lidarr and the albums of an artist

Lidarr tags an artist while a Lidarr title here is an album, so a Lidarr link's pull reads the
artist's tags on each of its albums. A link of Plex, Jellyfin, or Emby that pulls the same tag reads
each album by itself. Once an album of the artist carries the tag from such a link, or from a person
or an Auto Tagging rule here while such a link exists, `tag_mapping_split_artists` remembers the
artist for the Lidarr link, and the Lidarr link's pull gives the tag to none of that artist's albums
that such a link has. Each of those albums then carries the tag only where a media server or another
owner holds it, so two albums of one artist keep different tags while Lidarr holds the tag on the
artist. An owner here counts before any media server has taken the tag, because Lidarr's push can
land first, as it does while a media server does not answer, and the tag would otherwise reach every
album. An artist is not remembered while a media server's link waits to add the tag to an album that
carries it only through Lidarr, because that album keeps the tag through Lidarr until the add reaches
the server. The memory goes when Lidarr no longer carries the tag on the artist, when no media server
link pulls the tag any more, and with the link.
The media servers pull before Sonarr, Radarr, and Lidarr, so the Lidarr pull reads what they hold now.

The memory is what tells two changes apart that leave the same state behind, the artist holding the
tag in Lidarr and no album carrying it here: a person took the tag off the last album in a media
server, and a person added the tag to the artist in Lidarr. Only the first is an artist whose albums
carried the tag one by one.

The memory also says whether the tag is the artist's own in Lidarr, which it is when the Lidarr
link's pull had given it to the artist's albums before the artist was remembered. The albums of such
an artist that no media server link of the tag has keep the tag from Lidarr, because nothing else
holds them apart from the artist. The albums of an artist whose albums were tagged one by one get
nothing from Lidarr, because Lidarr holds the tag only for the albums that carry it.

Lidarr's push follows the albums. The artist gets the tag when one of its albums carries it from
another owner, and loses it only when none of its albums carries it, because a removal takes the tag
off the artist and so off every album, which `TitleTagMappingScopeSql::artistAlbumCarriesTag()`
adds to the owed operation.

| What changes | What follows |
|---|---|
| A person adds a tag to an artist in Lidarr, and no album of the artist carries it from another owner | Every album of the artist gets it here, and a media server's pushing link sends it to each album there. The next sync finds the servers holding it, remembers the artist, and the albums keep the tag through the servers, so the albums' owners settle at the second sync. The albums no media server has keep it from Lidarr. |
| A person gives a tag to one album, here or in a media server | Lidarr's push gives it to the artist, the artist is remembered, and no other album of the artist gets it, the albums no media server has included. |
| A person removes the tag from the last album that carries it, in a media server | The album loses it here, no other album gets it, and Lidarr's push takes it off the artist, which the next pull then forgets. When the tag is the artist's own in Lidarr and an album no media server has keeps it, Lidarr keeps it on the artist. |
| A person removes the tag from one album in a media server, while another album of the artist carries it | That album loses it here unless another owner holds it on that album, and Lidarr keeps it on the artist. |
| A person removes the tag from the artist in Lidarr, while a media server holds it on an album | The pull forgets the artist, the albums keep the tag through the media servers, and Lidarr's push gives it back to the artist, as a removal in one app does while another holds the tag. |
| A tag linked to Lidarr and to no media server that pulls it | Every album of the artist carries it, because Lidarr tags artists. |
| A person turns off the connection of a media server that holds the albums apart | The albums keep the tags they have, and nothing is queued, because the memory stays until the connection is on again. Only an album of an artist whose tag is Lidarr's own gets the tag from Lidarr while that connection is the one that has it. |
| A person unlinks the tag's last media server link that pulls it | The pull forgets the artist, every album of the artist gets the tag from Lidarr, as a tag linked only to Lidarr does, and Lidarr keeps it on the artist. |

## Connection settings

The Media Panel section of the tag sidebar filters active tags by Shown or Hidden.
Set appearance applies color, icon, and Media Panel choices independently to selected tags.
Keep current preserves each tag's value, including mixed visibility selections.

An enabled connection starts Off, with Pull direction, All tags, With the app schedule and
Archive the tag for a remote deletion. Name cleanup, Smart Case, random colors, and random
icons start off. Link same-named tags starts on. Settings belong to each connection rather
than to all instances of its app type.

| Mode | New remote tags | Existing links |
|---|---|---|
| Off | No new link is made and no review row is listed. | Their assignments continue to sync, and the card shows a sync of theirs that failed. A missing remote tag is not treated as deleted in this mode. |
| Review | An eligible tag appears under To review for Import, Link to, or Skip. | Their assignments continue to sync. |
| Automatic | An eligible tag is linked or creates a tag here. | Their assignments continue to sync. |

Changing Off to Review or Automatic opens a preview before the change takes effect. Pull
links bring remote assignments here. Both ways links also send local assignment changes to
the app. Both ways sets the direction of links the sync creates; it does not create remote
tags for every tag here. A person can link a tag here to a new app tag in the tag editor.
Its first push creates the remote tag, or finds one of that name, and the link then keeps the
tag's number. Sonarr, Radarr, and Lidarr receive a lowercase name with dashes, such as
`keep-forever`.

## Switching rules

A rule's On switch answers its own row, so the page keeps its place and an open preview stays open.
Turning a rule off writes only the switch, through `TitleTagRuleRepository::switchOff()`, so a rule
that no longer saves can still be stopped. Turning one on saves it, and a rule that does not save
stays off with the reason. `POST /ui/tags/rules/enabled` turns every rule the search shows on or
off, skips each already there, and names each that would not turn on. Run Now on a rule that is
off turns it on first.

## Sending a rule's tags

The rule dialog's Send to Connections lists each output tag with each enabled connection that
carries tags: Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby. `RuleTagSendService` reads the
connections from `TagSyncSettingsService::connections()`, the list the tag editor's Link a
Connection Tag offers, so the two never disagree, and in that list's order. A checked box becomes
the link the tag editor makes, Both Ways, through `TagLinkService`. A Sonarr, Radarr, or Lidarr
link uses the tag's label in the dashed form of `ServarrTagName`, and a media server's link uses
the label as it is, as the tag editor suggests both. A tag the app lacks is created on the first
push, which for a media server means the label or tag appears when the first title carries it, and
the box's line says so. A link that only pulled or was off is turned to send. A cleared box sets a
link that sent to Pull. Each box posts its key in `shown[]`, and the save changes only the sends
listed there, so a tag whose list did not load keeps its links. A box of a tag added after the
dialog opened shows what its link does. Enable All's question counts and names every connection
type a rule's tags reach, media servers included.

A connection whose sync is Off still takes a link a person makes, and its links push, because the
outbound comparison of Sync Title Tags covers every link of an enabled connection, whatever its
mode.

A rule never sends a tag to Sonarr, Radarr, or Lidarr while one of the app's own auto tagging rules
adds it, whether or not that rule also removes it. A media server has no such rules, so nothing
stops a send there. The two rules would undo each other on every sync. The save refuses such a
send by name before anything is linked, and the dialog shows its box off and locked.
`TitleTagMappingScopeSql::appRuleAddsTag()` holds the same test for every push: an assignment a
rule owns is no reason to send while the app's rule adds the link's app tag, so a link made
earlier stops sending that rule's tag. A manual assignment on the same link is still sent. The
test reads `mediamanager_auto_tag_rules`, which each catalog refresh rewrites, so a send starts
again once the app's rule is gone. The Auto Tagging pane marks a rule whose send is stopped.

A link that sends pulls the tag it sent back as an `integration` owner, so a Maintain rule that
lets go of a title would leave that echo holding the tag here and in the app.
`TitleTagRuleRepository` deletes the echo with the rule's own row: an `integration` row of a
sending link on the same tag and title, pulled after the rule gave the tag. Times are whole
seconds, so within one second the row written first came first, by `rowid`. An app tag pulled
before that is the app's own and stays, and so does the pull of a link the app's own
rule stops, which never sent the tag. With no owner left, the removal is owed and sent.

A rule run queues what the links of the rule's own tags owe for the titles it looked at, and no
other link, because the run changed no other tag, and a link of another tag would read a tag a
person gave the title in the app, which no pull has read yet, as one nobody wants there. For the
same reason a Save of Edit Title Tags queues only the links of the manual tags it changed. A
deleted rule, a save that takes a tag off a rule, and an exclusion queue the removal themselves,
in the transaction that deletes the rows, because no later run names a rule that is gone, a tag
the rule no longer gives, or an excluded title. Without that the next pull would find the tag
still in the app and keep it as the app's own.

A queued removal waits for the next Sync Title Tags run, and until then the app still holds the
tag, so a pull in between, such as a library scan's pull of the titles it touched, would take the
tag as the app's own. `TitleTagIntegrationService::syncInbound()` therefore takes no tag for a title
whose removal of that link is queued and not yet refused, and drops an earlier `integration` row of
that link and title. A removal the app refused, after `TitleTagOwedPushRepository::REFUSED_ATTEMPTS`
attempts, no longer waits, so the tag the app keeps counts as its own again. A Save of Edit Title
Tags deletes the queued pushes its own change supersedes before it pulls, so a tag a person gives
the title again in the same save is pulled as before.

## Decision path for one remote tag

The sync reads a connection's catalog before planning. It handles each tag in this order.
The tag's remote name and title count are the filter inputs throughout.

| State | Result |
|---|---|
| A link already holds the remote key | Keep the link. A media server's link, or a link with no stored name, takes the app's name. A Servarr link whose stored name differs is held. A Servarr link keyed by a name matches the catalog tag of that name, never a tag whose number reads the same. |
| The remote key is remembered as unlinked or skipped | Leave it out and show that reason in Skipped. |
| A connection filter excludes the tag | Leave it out and name the filter in Skipped. |
| The connection is on Review | List it under To review. A person can import it, link it to a chosen tag, or remember a skip. |
| The connection is on Automatic | Resolve a tag here in the order below, then link and pull its assignments. |

Resolution uses the remote name before any cleanup. Names of existing and former remote
links compare without case. Dashes, underscores, and spaces in those names remain distinct.
For an eligible new remote tag, the first available match wins:

1. The tag a former link on this connection held under the same remote name.
2. The tag a live link on another connection holds under the same remote name.
3. The tag a former link on another connection held under the same remote name.
4. A tag here with the same normalized label that no link holds.
5. A new tag.

Link same-named tags controls steps 2 through 4. Step 1 runs even when that setting is off.
A remote link name matches only when its letters differ in case. The local-label step also
uses the tag catalog's normalization, which collapses repeated whitespace and ignores
case. It does not fold dashes or underscores. For example, remote `Kids  Shows` can use
an unlinked local tag labeled `Kids Shows`, while `kids_shows` cannot.
A former link preserves where a removed connection link pointed, so a remote tag recreated
under a new ID can return to the same tag here. A user-archived match is left out with the
reason that the tag is archived here. A tag archived because an app deleted it is restored
and linked. A tag created earlier in this plan is treated as linked, so a later remote tag
cannot take it through the label step.

If cleanup produces an empty, invalid, or overlong label, the remote tag is skipped with an
invalid name reason. Among several live links under one name, the oldest link is tried
first. Among former links on other connections, the lowest connection ID is tried first.

When a new tag is needed, the sync can turn dashes and underscores into spaces, then apply
Smart Case. Known words use canonical spellings such as iPhone, YouTube, McAfee, AMZN, HBO,
DSNY, HULU, DTS, HMAX, IQIYI, MAX, PCOK, and DVD. Network and studio abbreviations also keep
their capitals, including ABC, ABS-CBN, BBC, CBS, NBC, ESPN, GMA, MGM, and WB.
Matching uses whole words without case, including possessives such as McDonald’s.
Codec and resolution names keep spellings such as
x265 and 1080p. Other words start with a capital. Uppercase abbreviations also capitalizes
unknown words of two or three letters with no vowel, counting `y` as a vowel.
`pmm` becomes PMM and `by` becomes By. Smart Case applies known spellings even when
Uppercase abbreviations is off. Mc and Mac prefixes have no general rule because ordinary
words and surnames have different spellings. If the resulting label is
already taken, the sync appends the connection name in parentheses, such as
`Waiting For Subs (Radarr Main)`. A further collision gets a number. Random color and icon
choices follow the label choice. These options run only when the tag is created, so later
edits stay in place.

For example, `waiting_for_subs` in Sonarr and `waiting-for-subs` in Radarr do not match by
remote name. If separator cleanup gives both the label Waiting For Subs, the later tag gets
the Radarr connection suffix. The preview offers Link Instead when the person wants them
to share one tag.

## Filters and groups

All takes every new remote tag. All except leaves out a tag when any filter matches. Only
matching takes a tag when any filter matches and requires at least one filter. Filters run
in their saved order. Name supports is, contains, starts with, ends with, and a validated
regular expression match, all without case. Titles supports less than and more than. A
regular expression that exceeds its runtime limit leaves out only that remote tag and
shows the filter failure. A filtered tag can be imported explicitly without changing the
saved filters.

A tag belongs to one user-made group or none. Group join filters use the same remote name
and title count as connection filters. Only a newly created tag is checked. The first group
in group order with any matching join filter takes it; a group with no join filters takes
none. Moving a tag by hand keeps that choice on later syncs. Deleting a group leaves its
tags ungrouped. A failed group match does not stop the tag import; the plan reports the
group error and leaves the new tag ungrouped.

## Held links

A Servarr tag ID says which tag a link means only while the app keeps that ID for that tag. A
reinstall at the same address, a restored database, a rename in the app, or a deleted tag whose
ID comes back names another tag with the same ID, and another app at the same address may have
no tag with that ID at all. A link is held when the name the catalog now shows for its ID
differs from its stored name, without case, or when the connection's catalog has tags but none
with the link's ID. `HeldTagLink` owns both tests, and nothing stores them, so the hold ends on
its own when the old name or the ID comes back.

An empty catalog holds no link while it may be a catalog not read yet or an app that was not
ready, but an app that answers two tag refreshes in a row with no tags at all has lost every
tag, as a reinstall does, so from the second such answer each link to one of its tag numbers is
held as gone. The tag refresh counts those answers in `mediamanager_empty_tag_catalogs`, which
holds a row only while the app answers with no tags and drops it at the first refresh that lists
one. The link then stays held by the general rule while its number is missing from what the app
lists, so a new tag the app makes after losing every tag does not end the hold, and only a tag
with the old number does. A link that
waits for its first push is keyed by a name and is never held this way. The first empty answer
holds nothing, and the pull takes it as unread too, so a title that had the tag only from the app
keeps it through one refresh that caught the app half started. `HeldTagLink::firstEmptySql()`
names that state. From the second empty answer the link is held and sends nothing, but it still
pulls, so a real removal of every tag in the app reaches Tabularr, and a title that had the tag
only from the app loses it here then. `HeldTagLink::pullsSql()` and `pullsRow()` say which links
the pull reads.

A held link sends nothing, and apart from a link to an app with no tags at all it pulls nothing.
The pull skips it, the outbound pass and the push queue
owe it nothing, the drain postpones rows already queued with the reason, and the remote clear
of Unlink is refused. The pull asks the held test again inside its write lock, because a tag
refresh can commit another name for the ID while the pull waits for that lock. The drain also
reads the app's tag list again before it sends, so a name that changed since the last catalog
read holds the link at once and is written to the catalog.

The test reads each connection's own catalog, so a library sync writes the tag list to every
connection it syncs, also when two connections reach one app at the same address.

Each new name logs one warning, which the Events page shows with the connection, the ID, and
both names. The catalog writer logs it when a write changes the name a link sees, so a second
sync under the same name adds no row. An ID that leaves the catalog logs one warning the same
way, when the tag refresh's prune removes it, with the ID and the name the link keeps.

The tag's row on the Title Tags page marks the held link, and the tag editor says why under the
link, how many titles wait for the tag to change in the app, and offers a way out. A link that is
not held but whose queued changes did not reach the app says under it how many titles wait and
what the last try said, which the drain stored with each row it postponed. When the ID names another tag now and the link sends, the warning
also says how many titles here Keep New Name would add to the app's tag, which
`TitleTagOutboundDiffer::addsOnceKept()` counts from the rows the outbound pass would owe.

| Button | Result |
|---|---|
| Keep New Name | Store the app's new name on the link, so it sends and pulls again, and pull its titles at once. A name that changed again since the editor opened is refused. A link whose ID is gone has no new name, so the editor does not offer it and a request for it is refused. |
| Link Another Tag | Open the link form for that connection. The new link replaces the held one, and the titles the held link pulled lose the tag unless the new link pulls them. |

Unlink still works on a held link. Its confirmation names the app's new name, when there is
one, and offers no clear in the app, because the tag that ID names now is not this one.

A rename here changes only the label, so it never holds a link. A link keyed by a name, which
waits for its first push, and a media server's link, which the server keys by name, are never held. Tabularr
cannot tell a deleted tag from an app that never had the ID, so an ID that leaves the catalog
holds its link rather than take the deletion path below, unless the app made the link's name
again under a new number.

## Skips, unlinking and remote deletion

Skipping a Review row stores its remote key for that connection. Unlinking removes that
link and the assignments it pulled, but keeps the tag here and its other links. The
remote key is remembered as unlinked, so a later sync does not recreate the link. Restore
removes the saved skip and imports the app tag in the same request. A tag left out by a
filter can also be imported explicitly. Unlink can clear the tag from remote titles when
the link pushes to the app; a failed remote delivery keeps the link for retry.

The Imported list of a connection unlinks the links checked there after one confirmation, and
`TitleTagPageController` then unlinks each of them in turn the way one link is unlinked, so it
stops at the first link the review service refuses and says which. Its Direction menu sets each
checked link to Pull or Both Ways through `TagLinkService`, the same change the tag editor makes
for one link.

Deleting a tag here unlinks each of its links the same way, so the next sync leaves those
app tags out until they are restored. The app tags themselves stay.

A link whose remote tag disappears from a nonempty catalog is handled when its connection
is on Review or Automatic. A Servarr link is taken as deleted only when the catalog shows the
link's stored name under a new number, as when a person deleted the tag in the app and made it
again, and the former link then moves the tag to the new number in the same run. A Servarr ID
that is simply gone holds its link, as "Held links" above says. Another live link to the same
tag here always keeps the tag. Otherwise the connection's Deleted in the app choice applies:

| Choice | Result after the gone link and its pulled assignments are removed |
|---|---|
| Archive the tag | Archive the tag as deleted in this connection. A recreated remote tag under the same name restores it. |
| Keep the tag | Keep the tag here. A former link can return a recreated remote tag to it. |
| Delete the tag | Delete it only when no other assignment, link, rule, filter, style, or preset uses it. Otherwise archive it and count the fallback. |

An empty catalog does not establish that every linked tag was deleted. A Servarr link keyed
by a proposed name, or a media server's link that sends its tag, is also not judged
deleted. Plex continues to list labels with no members. A Plex label leaves its catalog
only when Plex removes it, such as after Optimize Database, so an emptied Plex label does
not immediately trigger the deletion choice.

## Preview and application

The settings dialog previews with its unsaved values. The preview stages a different name
for a new tag, Link Instead for a name collision, or Import for a filtered tag. It writes
nothing. Import confirms a newly planned set of rows against the preview's fingerprint.
If the rows changed, it writes nothing, including the settings, and returns an updated
preview. A matching confirm saves the settings, applies the rows, pulls assignments for
the new links, and queues a reconcile scoped to the connection for outbound work. The
ordinary Automatic run plans and applies the same row types. To review is derived from
current Review plans, so it has no separate saved queue. With All chosen, its Connection column names
each row's connection, because two connections can offer a tag of one name, and with one connection
chosen the switch names it.

## Editing an app's tags on one title

Edit Title Tags writes a title's tags directly to Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby when Save
Tags is pressed. It opens from the title actions menu in the detail panel. An edit in file
view applies to the whole title. The bulk selection dialog continues to edit tags here.

### Sections and staged changes

The editor has This library and one section per enabled app connection whose satellite data
holds the title. Off connections, Pull links, and unlinked app tags remain editable. Disabled
or deleted connections and Tdarr have no section. A title no app reaches has
This library alone.

This library holds manual and rule tags. A tag owned only by links in the shown app sections
appears in those sections. Other automatic owners keep a locked token in This library.
Existing manual assignments remain editable there.

Each app section starts with the tags its stored satellite data gives the title. A linked
token uses the tag's label, color, and icon here. Its tooltip names the app's tag when the
names differ. An unlinked token uses the app's name without local styling.

Removing an app token stages a removal with an Undo control. Picking a catalog tag stages an
add. A staged token has a dashed edge and a tooltip saying what Save does. Picking a new tag
in This library moves it to every reaching app section with an enabled Both Ways link that
is not hidden on this title. The move takes the catalog option the link names, or, when no
catalog holds the link's app tag yet, the tag here itself as a send, described under "Created
tags". A Plex label exists only once an item carries it, and Jellyfin and Emby list only the tags
their items carry, so a tag newly linked to a media server has no catalog option until it reaches
a title, and without the send its pick would wait for Sync Title Tags. Save writes those adds to
the apps. A pick with no such link remains a manual assignment here and follows the ordinary
link push.

### Save and results

Save resolves each requested app tag through its gateway, creates new tags as needed, and
applies removals before additions within each connection. Direct writes run inside the
request regardless of sync mode or link direction. They do not wait for an owed push.

Sonarr, Radarr, and Lidarr report each returned item's tags in the editor response. The mirror
stores that complete reported set before a pull of this title on every connection, so a tag a
person gave the title in another app is owned here before the cleanup asks what each link owes. An accepted item missing from the response takes the requested change instead.
Plex also mirrors the accepted requested change because its response carries no tag state.
Jellyfin and Emby read the item back after the write, so the mirror stores the tags the server kept.
The manual changes here, ownership cleanup, and link queue updates share one transaction.
The request then drains queued link work and publishes the title's tag change. It drains up to
the inline limit of 500 pushes once for each link this Save made, taking that link's pushes before
any other, so the note of each section, that Save adds the tag to this title and 500 others, holds
for every new link however many older pushes wait.

Lidarr tags artists, while a Lidarr title here is an album. Writes, refreshes, and the mirror
address the album's artist, so every album of one artist shares its tags in Lidarr, and its albums
here share them except where a media server tags them album by album, as "Lidarr and the albums of
an artist" says. An album row with no artist ID has no item to tag. Plex, Jellyfin, and Emby tag the album itself, so a Save there
changes this album alone.

| Outcome | Editor behavior |
|---|---|
| Kept | The app accepts the chosen state. When all writes are kept, the dialog closes and the lane refreshes. |
| Reverted | The app adds a removed tag back or strips an added tag. The dialog stays open on saved state with a result naming the app, tag, and stored rules. The reverted choice is not staged again. |
| Failed | The result names the app and its error. Other writes still apply. The failed choice is staged again for another Save, including a created name when creation failed. A copy of a series that Sonarr or Radarr holds at another folder fails this way, naming that folder, and nothing is sent. |
| Undone by a link | The app accepts the write, but a link owes the opposite change because of the owners here. The dialog stays open and explains that link. |

A failed direct write skips its ownership cleanup and is not queued for retry. Link
convergence still uses owed pushes. An invalid app change payload or a connection without
this title is refused before any write. The refusal reason appears in the footer.

### Warnings

Warnings describe the rules and settings that the last catalog refresh stores. They name
auto tagging rules, release profiles, indexers, download clients, connections, and import
lists. Delay profiles and settings whose names could not be read use counts. A failed rule
refresh retains previously stored rules. An older app's missing auto tagging endpoint means
it has no rules to list.

Staged removals warn that matching rules can add a tag back. Staged adds warn when a rule
removes tags automatically from titles it does not match. The app's rule specifications are
not evaluated here. Sonarr and Radarr apply their rules during the write. Lidarr's editor
runs no rules, so its warning names the next artist refresh. A Lidarr write can read as kept
and then change at that refresh.

Each app section says that other programs can change its tags again. This app cannot identify
those programs. Open tag settings opens the Servarr connection's Settings → Tags page using
its configured browser address and base path. Plex, Jellyfin, and Emby have the note without a
settings link.
The editor never creates, changes, or deletes an app's rules or settings.

### Ownership cleanup

A removal on an enabled Outbound or Both Ways link that is not hidden deletes the linked
tag's manual assignment and excludes each rule that owns it on this title. A rule exclusion
removes all assignments that rule gives the title. Cleanup runs whether the app keeps or
reverts the removal. A Pull link leaves manual and rule owners alone. A hidden link has no cleanup.
The rule token's remove control in This library applies its exclusion immediately.

Other app links keep their owners. A staged removal warns when another app's imported owner
makes a pushing link add the tag back. It also warns when removing the last owner here makes
another app's pushing link remove its tag or label. A Pull link's removal can cause that loss
when its imported assignment is the last owner.

An add kept on a pushing link gains a manual owner if nothing here owns the linked tag.
An Outbound link therefore keeps the added tag. A Both ways link normally supplies its own
owner through the pull. Queued work superseded by a direct write is removed before the
service queues what the links now owe. A repeated write the app reverts is marked refused.

### Hides

A reverted removal offers Hide on This Title for each enabled link that is not already
hidden, beside Open tag settings. An unlinked tag offers only Open tag settings, because it
is not a tag here. Hide applies immediately and preserves other staged choices in the editor. It changes only that link on that title and sends no write to its app.

The hide records `tag_mapping_exclusions`, deletes the link's imported assignment on the
title and deletes its queued or refused push. Later pulls skip the pair and the outbound
comparison owes no operation for it. Other owners remain. Hiding the last owner can make
another app's pushing link remove its tag, which the hide action's warning names.

A hidden token is muted and offers Show here. It keeps its remove control while the app
still holds it. A hidden tag absent from the app is a fixed muted token. Show here applies
immediately, removes the exclusion, and pulls only that link and title from stored membership.
Unsaved choices survive that editor refresh. A direct app add does not clear the hide.

Unlinking or deleting a link, or deleting the title, removes its hides through foreign key
cascades. A database backup preserves hides. The title tags configuration export excludes
them, as it excludes per-title rule exclusions.

### Created tags

A tag here and the app tags it reaches are one tagging system, so a name typed in an app section
that is a tag here, compared as `TitleTagService::normalizeLabel()` compares tag names, is offered
as that tag, drawn as its chip: Send 4K to Plex. It is not offered as a new, separate app tag, and
it takes the place of an unlinked catalog tag of the name its link would use. A tag whose link
names a catalog tag is that tag's own option, and a name whose app tag another tag here links to
keeps that tag's option. Save posts the tag's ID under `send`:

- When the tag has no link to the connection, Save writes the app tag of its name to the title
  and then links the tag Both Ways through `TagLinkService`, as a checked box of the rule dialog
  does, with the label as it is for a media server and the dashed name for Sonarr, Radarr, and
  Lidarr. It queues what the new link owes on every title that has the tag, and the inline drain
  sends up to `TITLE_TAG_PUSH_INLINE_LIMIT` of those pushes with the save, which leaves the rest
  queued for the next Sync Title Tags run. Each new link gets a drain of its own, in which
  `TitleTagOwedPushRepository::claimReady()` takes that link's pushes before the older pushes that
  wait, so the count each section names holds whatever waits in the queue and however many links
  the Save makes, and every other drain keeps the order by link number. The section says so before Save, with the count: the
  connection's titles that have the tag, from `TitleAppTagEditorQuery::tagTitleCounts()`, and this
  title when it lacks the tag. When more of them than the section's `save_sends`, the inline
  limit, wait besides this title, the section also says that the next Sync Title Tags run adds
  the tag to the rest.
- When the tag links to the connection already, Save adds the link's app tag to the title alone.

`TitleAppTagEditService` refuses a send before any write when the tag is gone or archived, or
when the app tag of its name is linked to another tag here, naming that tag.

Typing a name that is no tag here and that the section does not offer adds a Create option
naming the destination app. For Sonarr, Radarr, and Lidarr the option shows the lowercase name
with dashes that `ServarrTagName` produces. Plex creation sends the typed name. Save creates or
resolves the tag and adds it to the title, and then makes a tag here of the name as typed, linked
Both Ways to the new app tag, so nothing Save creates sits outside the tagging system. An app tag
a link names already gets no new tag here. A created name that is a tag here already, active or
archived, is refused, because the editor offers such a name as the tag.

Plex matches a label name without case. A write of a label Plex already has keeps that
label's case. Plex sets the case of a new label itself, so a first write of `shared` can
create `Shared`. The mirror holds the written name until the next catalog refresh.

Jellyfin and Emby also find a title by a tag without case, but each item keeps the spelling its
update sent, so the gateway reads the server's tag catalog when it resolves a tag and writes a
tag the server holds already in the server's spelling. The editor names a media server's tag in
lowercase, so without that read a tag picked from the list would reach the item in lowercase.
A tag the server does not have yet is written as it was typed.

Created Servarr tags enter `mediamanager_tags` before the next catalog refresh. Plex creates
a label when an item first carries it. The modal does not insert its numeric label catalog
row, which comes from Plex's later catalog refresh.

### Reconcile and refused pushes

A connection that was never read, with no catalog rows and no recorded run, has nothing for the
sync dialog's Name Preview to show, as on a new install before its first library scan. The
dialog then offers Read Tags Now, `POST /ui/tags/sync/{id}/read`, which launches a preview run
of Sync Title Tags scoped to that connection. The preview reads the app and writes the catalog,
as every run does, and applies no plan, so the mode does not matter. A preview of an off
connection records its run as well, because an off connection's run is that read alone, so an
app that holds no tag reads as read afterwards and the dialog says it has none. The answer is a waiting
line that names the run's job, and `app/settings-title-tags-sync` asks for the dialog's live
parts again when the live update says that job ended.

Every enabled Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby connection in the reconcile's scope refreshes
its catalog, even when Off with no link, and a Sonarr, Radarr, or Lidarr refreshes its roles and
rules too. Each refresh is one request for the whole app: a Plex refresh reads the label catalog
alone, and the Plex sync reads which titles carry each label. Off creates no new links and applies
no plan, so a connection's sync settings name its tags before its sync is turned on. The daily
backstop maintains the warning data, and each attempted connection refresh records its time and
error.

A change here queues a push only where the app's stored tags disagree with what a pushing
link owes, the comparison the reconcile makes after its refresh. A queued push of the
opposite operation is replaced even when the app already agrees, so it cannot undo the
change. A Save on a title therefore sends nothing for links whose app already matches.

A queued push uses the same response and mirror as a direct write. When the app reverts it,
the pair becomes refused and logs one Events warning. The same operation is not sent again
on each reconcile. A changed intent replaces the refusal. The differ deletes a refusal once
the app and link agree. Changing a rule in the app alone does not release a refused push.

A push from a copy is refused before it is sent. The Sonarr or Radarr gateway leaves out a
title whose item ID another title keeps when the app holds the item at another folder, and the
pair becomes refused with one Events info line naming that folder. The copy's satellite keeps
the series' tags, so it still shows them. The row stays until the intent changes, as above.

A push is sent only to an ID that still names the title. Sonarr, Radarr, and Lidarr number
their items from one upward, so an app whose database was restored, or rebuilt and filled again,
can hold another title under the ID a satellite row stores until the next Scan & Update reads
the app again. Before the write, `ServarrRemoteTagGateway::withoutOtherTitles()` reads every
item it is about to tag through `ServarrItemClient::readItems()` and holds each record against
the provider ID the row stores: `tvdbId` for Sonarr, `tmdbId` for Radarr, and `foreignArtistId`
for Lidarr. A row with no provider ID is held against the title's folder instead. An item that
names another title, one the app no longer holds, and one whose read goes unanswered are left
out of the write, and their rows stay owed with a line that names the connection and asks for
Scan & Update.

The editor shows refused pushes under their app sections. A refused add offers Add Again,
which stages a direct add. A copy's refused push shows its stored line and offers no Add Again. A Save that sticks lets the next reconcile clear the refusal.
Lidarr's later rule application cannot be detected from its editor response. A queued add
that Lidarr strips on an artist refresh can therefore be sent again after each refresh.

## Schedules and scans

The reconcile task runs Auto Tagging rules, drains queued outbound changes, refreshes each
covered connection's catalog and syncs its new tags, pulls inbound differences, then
compares and sends outbound differences. The comparison, `TitleTagOutboundDiffer`, asks each link
only about the titles that hold its tag here or that the app holds it on, which it gathers in one
pass over each connection's satellite rows, so it never walks every title and stays quick on a
large library. It runs once at a time. A scoped run limits the
connection steps, while the rule and initial owed push drains still cover their whole queues.
Every enabled Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby connection is covered. The daily Sync Title
Tags schedule is the backstop across all covered connections. With no media manager or media server,
as on an install of TMDB and TheTVDB alone, the run applies the Auto Tagging rules and skips every
connection step, each with what it needs, and its log and its closing line speak of the rules
alone, because Auto Tagging needs no connection and the schedule keeps it applying the rules a
person saves.
A connection that fails to refresh or apply records its error while the other connections
continue.

| Trigger | Tag work |
|---|---|
| With the app | A force Servarr phase of [Scan & Update](../site/content/manual/system-tasks/scan-update.md) or [Deep Scan & Update](../site/content/manual/system-tasks/deep-scan-update.md) queues one reconcile for the covered Sonarr, Radarr, and Lidarr connections. A force media server phase, or the sync task of Plex, Jellyfin, or Emby, does the same for the covered connections of that server. Only connections on this schedule and with mode on are queued by the trigger. |
| Own schedule | One `sync-title-tags` schedule row runs for the connection at its saved interval. Settings → System Schedules owns its interval and pause. |
| Plain library scan | No full app tag sync is queued and no remote tag catalog is read. Existing inbound links can reconcile only the titles in the scan's changed-title ledger, and then every enabled rule runs over those titles alone. Their pushes wait for the next reconcile. An empty ledger does no tag work. |
| Daily backstop | One reconcile covers every enabled Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby connection. |

An own schedule keeps its row, interval, and pause while the connection is disabled or
deleted. The scheduler advances its due time without launching a task and Settings →
Schedules names the reason. It resumes when the connection is enabled again. Changing a
connection's app type removes its tag links, pulled assignments, queued pushes, skips,
former links, sync settings, and own schedule. The local tags remain.
An Off Sonarr, Radarr, or Lidarr connection refreshes its catalog, roles, and rules when its
own schedule fires, and an Off Plex, Jellyfin, or Emby connection refreshes its catalog, even
with no link, and does no other tag work.

## Configuration transfer

A database backup preserves the links, skips, groups, settings, and former links. The Title
tags configuration export, format version 7, carries the same rows, and the settings bundle's
Title tags group is that export. A link, former link, sync setting, or skip names its
connection by config key and app type, so it lands on the connection here with the same key
and type, and one with no such connection is left out and named. A narrowed export of some
tags carries their links and former links, and no connection's settings or skips. An import
also reads version 5, whose rules ask for a track count of none as an empty one, and rewrites
those rules. A rule's condition names a library by its config key and name, as
[SETTINGS.md "What a file names"](SETTINGS.md#what-a-file-names) says. A rule that names one that is not
here, or holds a row ID as files before version 7 do, is left out and named. An import only adds rows, so a former link here keeps its tag over the file's under the same name.
A Sonarr, Radarr, or Lidarr link keeps the name the file gives it. When the catalog here names
the link's number otherwise, the link arrives held, and the person chooses Keep New Name or Link
Another Tag in the tag editor. A tag renamed here changes its label and not its link's name, so
its link arrives unheld.
A rule whose conditions cannot be read, and a policy whose settings cannot, is left out and named,
and the rest of the file is imported. `TitleTagRuleConditionValidator::validateStored()` judges a
rule, as `validateForSave()` judges one the Title Tags page saves. Both refuse a condition with no value
and one whose field cannot read its value, as [FILTERS.md "At a save"](FILTERS.md#at-a-save) says. A
condition that compares two fields is refused, because only a filter can hold one.

A rule an import adds arrives turned off, and so does a connection's own sync schedule, because the
next Sync Title Tags applies a rule and can push its tags. `TitleTagConfigurationTransfer::import()`
does that unless its caller keeps the switches, which a sealed settings file alone does. A rule that
is here under the same name keeps its conditions and its switch, and a policy and a link keep the
switch the file holds. `TitleTagImportSwitchedOff` names what arrived turned off. Import on the
Title Tags page says it in its answer, and Import Complete lists it, as SETTINGS "What a plain file
leaves off" says. A rule that is off has no queued titles, and turning it on queues a reconcile of
every title. A rule that arrives on gets the same queue row with its own, so the next Sync Title
Tags applies it to every title. The import itself tags nothing. After an import onto a fresh
installation, a recreated remote tag returns to the tag its former link names, as it would on the
installation that wrote the file.

## Tag sets

A tag set is tags with their groups, colors, icons, and Media Panel choices, and the Auto Tagging
rules that fill them. It travels from one library to another, from a file or from
presets.tabularr.com, so it never carries a connection, a link, a send, a safety policy, a switch
that is on, or anything that names a library. `App\Library\TitleTags\TagSets` holds it.

| Part | Holds |
|---|---|
| `TagSetFile` | The file: `version`, which is 1, `made_with`, `preset_type` as `tag_set`, `name`, and `config`, with `source` beside them for a set from the website |
| `config.groups` | Each group's `key`, `name`, `color`, and `icon` |
| `config.tags` | Each tag's `key`, `label`, `description`, `color`, `icon`, `group` as a group's key, `follow_group_color`, `follow_group_icon`, and `media_panel` |
| `config.rules` | Each rule's `name`, `description`, `tags` as the keys of its tags, `assignment_mode`, `file_match_mode`, `file_extensions`, and `conditions` in the stored shape |

A key names a tag or a group inside the set alone, so a rename on import leaves the set's rules
pointing at it. A rule's `file_extensions` is optional and a set written before it looks at every
file. The reader checks each word's spelling, but not whether a group exists, because the set comes
from another install with groups of its own, so a group this install lacks is refused when the rule
saves or leaves the rule's titles undecided. A set holds at most 50 groups, 200 tags, and 100 rules.

### What the reader refuses

`TagSetFileReader` is the one way in, for the Tag Sets view, Import from File, Export, and
the preset website. A set is whole or refused, and the refusal names the place, such as "Tag 1 holds
“links”. A tag set never carries a link to an app."

- A text past 2 MB, `TagSetFile::MOST_BYTES`, is refused by its size before it is decoded. It is
  `ImportLimit::MOST_BYTES`, which the preset builders' Import shares. Import from File checks a file
  against the same limit, which its dialog carries, before it reads a byte.
  The size counts each line end as one byte, because a browser sends a form's line ends as CRLF,
  so a set the dialog measured at the limit is read at the same size.
- A version written as `1.0` or as the text `"1"` is refused with the whole number to write.
- A key the format does not have is refused. A key that would carry a connection, a link, a send,
  a safety policy, or a library says which, wherever it stands in the file, and `enabled` on a
  rule says that every rule arrives turned off.
- A condition on Library, on an app's remote ID, or on the title tags is refused, because each
  reads what only the library it came from has.
- A condition value that names a folder is refused: one that starts with a drive, a share, a home
  folder, or a slash under an operator that matches from the start, and one that holds a drive's or
  a share's folder anywhere. A part of a folder's name, such as `anime` under Contains, is taken.
- A condition passes `TitleTagRuleConditionValidator::validateStored()`, as a stored rule does.
- A text that hides a character, a color the picker does not offer, and an icon that is no Font
  Awesome class are refused, as are two tags of one label, two rules of one name, and a rule that
  gives a tag the set does not hold.

### Export and import

Export Tag Set on the Tag Sets view writes a set of the rules and tags a person picks.
`TagSetExporter` brings each picked rule's tags and each tag's group, reads the file back with the
reader, and leaves out a rule the reader refuses, with its reason. No row ID of the library leaves
it.

`TagSetImporter::plan()` says what an import adds and which tag names are taken here, without
writing. `apply()` takes a choice for each taken name, Use Yours, which gives the set's rules the tag here, or Rename the set's
tag, and adds everything in one transaction, so a refusal leaves nothing behind.

- A group of the same name is the one here, and a new one carries no join filters.
- A tag of yours that a set's tag uses keeps its own looks and group. A renamed or new tag takes the set's.
- A rule whose name is taken gets a number. Every rule arrives turned off, with no queued titles.
- A rule keeps its description in `config_json`. An edit in the rule dialog, which shows none,
  keeps it, and Export Tag Set writes it back, so an imported set exports as it came in.
- Nothing is tagged, linked, or sent. A tag reaches an app through a link the person makes later.

The import answers with the Auto Tagging pane, and the page opens each added rule's preview in
turn, because htmx keeps one request of the page's at a time.

### The Tag Sets view

The Title Tags page lists the sets under Tag Sets, beside Auto Tagging. It holds the sets that
come with the app, under `web/assets/templates/tag_set`, which `IncludedTagSets` reads as a
stranger's file. The website's sets come in through Import from File.
`POST /ui/tags/sets/preview` reads a set that comes with the app or a pasted file, and answers its
plan or the reader's reason. `POST /ui/tags/sets/import` reads the text again before it adds anything.

The starter rules are the rules of Starter Rules, the first set that comes with the app.
[PRESET_TEMPLATES.md "Starter rules"](PRESET_TEMPLATES.md#starter-rules) says how a person adds one
of them alone.

## Deleting a tag

`TitleTagDeleteService` deletes a tag in use. The tag leaves every title, each app link is
unlinked and remembered as unlinked, a rule stops adding it, and its workspace goes. A saved
filter, style, rule condition, or safety policy that matches on the tag refuses the delete and
is named, because deleting the tag would widen it or switch it off without a trace. The app
tags themselves stay.

## Why it works this way

- Every table points at a tag by `tags.id`, never by label, so a rename here breaks no link,
  group, or assignment. The remote side keeps the key each app identifies a tag by, which a
  rename there does not change either.
- A link always names its connection, and each instance is its own connection. A Servarr tag
  ID means a different tag on each instance, so a link keyed by the app type alone would be
  wrong as soon as a second instance exists. The same reason makes a deleted key
  that is added again as another type drop the connection's links: a Sonarr link on tag ID 208 would otherwise pull and push another app's
  tag 208.
- A Servarr link holds rather than follows a new name for its ID, because the app cannot tell
  a rename from another tag that reuses the ID. Following the name would put another
  instance's tag on titles here and then push this tag's titles into it.
- Names match only without case. Spaces, dashes, and underscores stay distinct, and the app
  never guesses that two remote tags mean one thing. The person joins them in the preview.
- Jellyfin and Emby take part as Plex does, because tags are for every media server. Their
  tags include the keywords TMDB gives a title, so their sync's Tags filter, rather than a rule
  of the code, keeps those keywords out of this library.
- A Jellyfin or Emby tag is written by posting the whole item back to `POST /Items/{id}`,
  because neither server has a request that changes tags alone. The gateway reads the item
  first, on Emby through the administrator's user-scoped read, changes only its tags, posts all
  of it, and reads it again, so a tag the server did not keep counts as refused.
- A connection's mode governs only remote tags the app has not linked yet. A link made by hand
  is an explicit choice, and Off does not undo it.
- Both ways never creates remote tags for the tags here. A tag reaches an app only through a
  link, because pushing every tag into every app would fill each app with tags it never asked
  for. A tag created in Sonarr, Radarr, or Lidarr is lowercase with dashes, because Sonarr
  lowercases a label but keeps its spaces and apostrophes.
- A remote deletion keeps a tag another link still holds, so a deletion in Sonarr does not
  destroy a tag Radarr still carries.
- Turning a connection on opens the preview first, because the first sync links every tag the
  app has and assigns each to every title that carries it, the largest write the page starts.
- The review list is derived from the catalog, the links, the skips, and the filters, so it
  cannot go stale.
