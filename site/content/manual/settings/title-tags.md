---
title: Title Tags
description: A title tag is your own label on a whole title, and it can link to the tags of Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby. Auto Tagging gives tags by rule, on the file name or anything else the Media Table filters on. These are the dialogs that make, link, and sync title tags.
order: 6
where:
  - Settings → Title Tags
  - Media Table, the media panel
covers:
  - page:Settings.Tags
  - src/Web/Views/pages/settings/tags.php
  - src/Web/Views/partials/settings/tags
  - src/Web/Views/partials/tags/title-strip.php
  - web/assets/js/app/settings-title-tags-tag-menu.js
  - web/assets/js/app/settings-title-tags-definitions.js
  - web/assets/js/app/title-tag-editor.js
  - web/assets/js/app/title-tag-panel.js
  - src/Web/Controllers/TitleTagController.php
  - src/Library/TitleTags
  - src/Web/Views/partials/settings/tags/rule-sends.php
  - src/Web/Query/MediaTableTitleTagRuleMatcher.php
help:
  - page:Settings.Tags
  - dialog:title-tags#tags-on-one-title
  - dialog:title-tag-new#tags-on-one-title
  - dialog:tag-editor#edit-a-tag
  - dialog:tag-appearance#appearance-of-several-tags
  - dialog:tag-group#groups
  - dialog:tag-link#links-to-connection-tags
  - dialog:unlink-tag#links-to-connection-tags
  - dialog:merge-tag#merge-or-delete-a-tag
  - dialog:delete-tag#merge-or-delete-a-tag
  - dialog:tag-rule#make-a-rule
  - dialog:tag-starters#the-auto-tagging-page
  - dialog:tag-rule-preview#the-auto-tagging-page
  - dialog:tag-set-import#tag-sets
  - dialog:tag-set-export#tag-sets
  - dialog:tag-set-file#tag-sets
  - dialog:tag-policy#safety-policies
  - dialog:tag-workspace#workspaces
  - dialog:tag-export#export-and-import
  - dialog:tag-import#export-and-import
  - dialog:tag-sync#sync-settings
  - dialog:tag-sync-preview#sync-preview
---

Come here to make tags for your titles, to have rules add and remove them, and to send them to Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby. A tag belongs to a whole title, a movie, a series, or an album, and applies to every file of that title. It survives a file being replaced, a rename, and a rescan. {page:Settings.Tags} is where your tags live, and {task:15411cb5} keeps them in step with the connections.

## The Title Tags page

{page:Settings.Tags} opens with a card for each connection that has tags: Sonarr, Radarr, Lidarr, Jellyfin, and Emby tags, and Plex labels. Its *Off*, *Review*, and *Automatic* switch is the connection's sync mode, the arrows button syncs it now, and the gear opens its [sync settings](#sync-settings).

Below the cards, the left column narrows the list. It holds:

- *All tags*
- *Local only*, for tags that no connection links to
- *Archived*
- one entry for each connection, with the number of its links, and a gray dot when its sync is *Off*, because a connection whose sync is off still syncs the tags linked to it
- one entry for each group

The list shows each tag with the connection tags it is linked to, its group, and how many titles have it. Checking tags enables *Set Group*, *Set Appearance…*, *Archive*, and *Clear* above the list. That row stays pinned under the page's title while you scroll down the list, so you can act on the tags you checked from anywhere in it. A tag's own menu edits, links, merges, or deletes it. You can also drag a tag onto a group in the left column, from every list of tags, *Local only* and *Archived* included. Dragging a checked tag moves every checked tag with it.

A connection's entry in the left column lists its tags under *Imported*, *Skipped*, and *All*, and the *Imported* list shows each link's *Direction*, *Pull* or *Both Ways*. Checking links there enables the same *Set Group*, *Set Appearance…*, *Archive*, and *Clear*, which change the tags here that the links lead to. It also enables *Direction*, which sets each checked link to *Pull* or *Both Ways*, and *Unlink…*, which asks once and then unlinks each checked link. A row's menu is the tag's own menu, with *Direction* and *Unlink…* added for its link. In *Imported* and *All*, dragging the chip of the tag here onto a group in the left column moves that tag, and the tags of the other checked rows when its row is checked. A connection tag that is not linked to a tag here has no chip to drag.

In a window narrower than 960 pixels, a button showing the open view replaces the left column and lists every view with its count. Use *Set Group* to move a tag to a group there. Where there is no room for a group's name, its first letters show beside its color, and hovering, focusing, or tapping them shows the name. A tag with five or more links shows three, and clicking the number of the rest opens them.

*Import* and *Export* in the page header move the whole configuration as JSON, described under [Export and import](#export-and-import).

## Tags on one title

*Edit Title Tags* opens from *Title Tags…* under *Edit* in the title commands of the [media panel](/manual/media-table/the-detail-panel), and changes the tags of the whole title in any view. The dialog lists the tags set here first, then a section for each connection that has the title, named after that connection.

A tag is either on or off for a title, whoever turned it on, so you can remove any tag in the list. Each tag's tooltip says what changed it last and when, such as "Added by a change in Plex, Dec 12, 2026" or "Added by the Auto Tagging rule “4K”". The *History* section at the bottom of the dialog lists the title's tag changes, newest first, and each line says what changed, where, and by whom, such as "The tag “4K” was removed by you in Tabularr."

*Save Tags* writes the changes to those connections in one go, whatever the connection's sync settings say. Until then, a removed tag is shown with a dashed edge, and *Cancel* throws away all the pending changes.

Removing a linked tag in a connection's section takes it off the title here too, and off every other connection the tag is sent to.

A connection can undo a change. Its own auto tagging rules may add a removed tag back or take an added one off, and the dialog then stays open and says what happened. *Open tag settings in Sonarr*, or in Radarr or Lidarr, under the section opens that connection's own tag settings, except for Plex, Jellyfin, and Emby, which have none. The dialog never changes a connection's rules.

A copy of a series in a second root folder shows the series' tags, but Sonarr only knows one of the two folders. A tag sent from the copy would change the series there, along with every release profile or indexer tied to that tag, so the copy sends no tags. *Save Tags* names the folder Sonarr knows, and a link's change on the copy waits under its section with the same note. Change the tags from the title in that folder. Radarr works the same way.

Typing the name of a tag you have here in a connection's section offers that tag, as *Send* with the tag and the connection's name. When the tag has no link to that connection, *Save Tags* links it *Both Ways*, as a checked box under *Send to Connections* does, so the connection gets the tag on every title it holds that has it, and the line under the section says how many before you save. *Save Tags* sends the tag to this title and up to 500 others at once, and the next {task:15411cb5} run sends it to the rest. When the tag is linked there already, the tag is added to this title only. A name that is no tag here offers *Create* in that connection, and *Save Tags* also makes a tag of that name here, linked to the new connection tag.

A tag you pick in *Search tags to add* moves to each connection section whose link of that tag runs *Both Ways*, so *Save Tags* sends it there at once. That holds for a Plex label no title has yet, which Plex makes when the first title gets it.

*New Tag* creates a tag from inside this dialog. It asks for a *Label*, a *Description*, an *Icon*, and an *Appearance*, and shows a *Preview*. *Save Tag* adds it to the title's list.

## Edit a tag

*Edit Tag* opens from a tag's row on {page:Settings.Tags}, and *New Tag* on that page opens the same fields.

| Field | What it decides |
|---|---|
| *Name* | The tag's name here. Changing it breaks no link, group, or assignment. |
| *Description* | A note about the tag. |
| *Group* | The one group the tag belongs to, or none. |
| *Media Panel* | Whether the tag shows in the media panel. A hidden tag is still available in filters, rules, and the tag editor. |
| *Color* | A color that adapts to the theme, white or black in every theme, or a *Custom Color…*. *No Color* removes it, and a switch can make it follow the group's. A new tag starts with no color, which shows as a plain chip. |
| *Icon* | An icon from the list or *More Icons…*. *No Icon* removes it, and a switch can make it follow the group's. |

*Linked connection tags* lists the tag on each connection that this tag is linked to, with how many titles have it and the sync direction. *Link a Connection Tag* picks a connection and then one of its tags.

A link at the bottom opens the tag's titles in the {page:MediaTable}. *Archive* moves the tag to the *Archived* list, where *Restore* brings it back. An archived tag stays on its titles and keeps syncing.

## Appearance of several tags

*Set Appearance* changes the *Color*, *Icon*, and *Media Panel* choice of the tags checked on {page:Settings.Tags}. Each starts at *Keep Current*, which leaves every tag's own value alone, so *Apply* only changes what you chose. *Choose* shows the colors or icons with none selected until you select one.

*Follow Group* uses the group's color or icon, and updates when the group's changes. A tag with no group uses the default.

## Groups

A tag belongs to one group or none, and *Edit Group* sets the group's *Name*, *Color*, and *Icon*. *Preview* shows the group as the left column will show it, with its number of tags, and the chip of a tag that follows the group's color and icon. It changes as you type the name and pick the color and the icon. When *New Group…* in a tag's *Group* list opened the dialog, the chip carries that tag's name.

*New tags join automatically* has the filters that decide which tags join. They are checked once, when a sync creates a tag, so a tag you move out by hand stays out. The first group in order with a matching filter gets the tag, and a group with no filter gets none.

*Delete Group* asks first. It deletes the group and the filters that add new tags to it. The tags stay, without a group, keeping the colors and icons they show.

## Links to connection tags
<!-- earlier name: Links to app tags -->

A link connects a tag here to one tag on one connection, and several connections can link to the same tag. *Pull* brings each change made in the linked connection here and sends nothing back, so a tag you remove here stays removed. *Both Ways* also sends each change made here, by you, a rule, or another connection, to the linked connection. A connection tag that doesn't exist yet is created along with the first one.

When a tag is added on one side and removed on the other between two syncs, the addition wins, and the title's *History* says so.

*To review* lists the new tags of every connection whose *Mode* is *Review*, and with *All* chosen, its *Connection* column says which connection each tag comes from. *Link to a tag here* opens from a row waiting for review under a connection, and links that connection tag to a tag you choose. It says so when the connection tag is no longer waiting for review.

*Unlink from* a connection removes the link. The titles keep the tag, and the tag here stays, with its other links. The next sync skips that connection tag until you restore it from the connection's *Skipped* list.

*Also remove it from the titles in*, with the connection's name, appears when the link sends tags to the linked connection, and it first takes the tag off every title there that is also in your library. The tag itself stays in the linked connection.

### A link that stops

A Sonarr, Radarr, or Lidarr link remembers the number and the name the linked connection's tag had when you linked it, because those programs know a tag by its number. A link to a tag that the linked connection doesn't have yet learns the number when its first title is sent, so a tag here named only with digits, such as 7, is never taken for tag number 7.

When the linked connection later shows another name for that number, or no longer has a tag with that number, the link stops sending and pulling. That happens:

- after a rename in Sonarr, Radarr, or Lidarr
- after one of them is reinstalled or restored at the same address
- when another Sonarr, Radarr, or Lidarr now answers at that address
- when a deleted tag's number comes back on a new tag

Tabularr can't tell these apart, so it waits for you rather than tag the wrong titles.

A Sonarr, Radarr, or Lidarr that answers two tag refreshes in a row with no tags at all stops sending to its links the same way, because that is what one set up again from scratch answers. The links stay, and *Edit Tag* says under each link that the linked connection has no tags and how many titles wait for the tag to change there. Once Sonarr, Radarr, or Lidarr has its tags again, link another connection tag, or unlink it. One empty answer changes nothing here, so a refresh that caught Sonarr, Radarr, or Lidarr half started costs no link and no tag. At the second empty answer in a row, a link that pulls reads the answer, so a title that had the tag only from the linked connection loses it here, as it does when the tag is taken off there.

While a link sends tags, *Edit Tag* also counts the titles whose change the linked connection has not taken yet and quotes what the last try said, such as a connection that did not answer.

A warning mark sits beside the connection tag on the tag's row, and {page:Settings.Events} names the connection, the tag's number, and the names, once for each change. *Edit Tag* says the same under the link and offers a way out. When the number belongs to another tag now and the link sends tags, the warning also says how many titles here *Keep New Name* would add to that tag in the linked connection.

| Button | What it does |
|---|---|
| *Keep New Name* | Keeps the link under the linked connection's new name. Use it when you renamed the tag there. It isn't offered when the linked connection has no tag with that number. |
| *Link Another Tag* | Links another connection tag in its place, and every title keeps the tag. |

*Unlink from* still works on a stopped link, and it never offers to remove the tag from the linked connection's titles, because that number now belongs to another tag or to none. Renaming the tag here never stops a link, and the links of Plex, Jellyfin, and Emby follow the tag's name there. A link that comes in from *Import Configuration* keeps the name the file gives it, so it stops in the same way when the linked connection names that number otherwise.

## Merge or delete a tag

*Merge Into…* moves a tag's titles and connection links to the tag you choose, and then deletes it. Rules, policies, saved filters, and styles that used it switch to that tag, and each *Both Ways* link then adds its connection tag to the titles in its connection that have the merged tag. *Merge and Delete* names the tag it removes.

*Delete Tag…* removes the tag from its titles and deletes it. Each of its links is unlinked the same way, so the next sync skips those connection tags until you restore them. When a saved filter, style, rule, or policy uses the tag, the question names each one instead, since deleting the tag would change what they do, and offers *Merge Into…* instead of deleting.

## Auto Tagging

An *Auto Tagging* rule gives its tags to every title that matches its conditions. A condition can read anything the *Media Table* [filters](/manual/media-table/filters) on: the file name and path, every track MediaInfo reads, and what Sonarr, Radarr, Lidarr, Plex, Jellyfin, Emby, TVDB, TMDB, and NFO files say about the title.

A rule's tags are [title tags](#tags-on-one-title), so they show in the media panel, filter the table, and style its rows. Checking a connection under *Send to Connections* sends them to Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby, where a release profile, a download client, or a smart collection can use them.

### The Auto Tagging page

*Auto Tagging* opens from the left column of {page:Settings.Tags}. It lists each rule with the tags it *Assigns*, its *Mode*, the titles its last run matched, and its *On* switch. Hovering the title count shows what the last run added and removed. A rule's menu holds *Edit Rule*, *Preview*, *Run Now*, and *Delete Rule*. *Preview* opens a dialog named after the rule with the titles it would tag: how many match, how many it would add the tag to and take it from, its conditions as one sentence, and a sample of the matching titles. Nothing in the preview is saved.

A rule that has never run says *Not run yet*, with *Run Now* beside it. Hovering *Not run yet* says when it runs: at the next {task:15411cb5} run, or not until you turn it on. *Run Now* on a rule that is off asks first, then turns it on and runs it.

The *On* switch changes only its own row, so nothing else on the page moves. *Enable All* and *Disable All* switch every rule the search shows. *Enable All* asks first, because each rule it turns on tags titles at the next {task:15411cb5} run. The question counts the rules it turns on and how many of them send their tags to a connection, and names those connections, across every page of the search. A tag you archived is not counted, because a rule that turns on gives no archived tag. A rule that can't turn on, such as one with a condition that has no value, stays off. The message gives each reason once, names the first three rules it kept off, and counts the rest.

With no rule yet, the page says what a rule does and offers *Starter Rules* and *New Rule*.

*Starter Rules* lists the rules Tabularr ships, such as 4K, Dolby Vision, HDR10+, Remux by File
Name, Anime by Folder, No English Subtitles, Commentary Track, Low Bitrate 1080p, Dual Audio,
Atmos, Missing Episodes, and Wrong Media Server Match. *Add* saves one with its tag, switched off, and
opens its preview, the dialog *Preview* in its menu opens. Turn it on to tag them. A tag here with the same
name is used rather than a new one. The same twelve are the *Starter Rules* [tag set](#tag-sets),
which adds them all at once with their groups.

A rule you add from *Starter Rules*, or save from *Start From* without a change, takes a later fix of
its starter when an update ships one, and keeps its tags and whether it is on. A rule you
change in any way, its name included, stays as you saved it, even when you set it back by hand.

*Send Stopped* beside a rule's name means one of its tags reaches a connection whose own auto tagging rule adds the same tag, so this rule doesn't send it there. Hovering it names the linked connection's rule, as [Sending to connections](#sending-to-connections) explains.

### Make a rule

*New Rule* opens the *New Auto Tagging Rule* dialog, and *Edit Rule* in a rule's menu opens the same dialog as *Edit Auto Tagging Rule*. *Start From*, *Name*, and *Enabled* sit at the top, and under them the rule reads as one sentence: "Tag a title when *any file* among its `@video` files meets the conditions, and *leave the tag on* when it stops." The sentence holds three of the rule's choices, the conditions follow it at the dialog's full width, and the tags the rule gives and the connections it sends them to share the last band. Two rules can't share a name.

In a new rule, *Start From* fills the dialog from a starter rule, switched off, and shows its preview. A starter's tag that doesn't exist yet shows under *Output Tags* as a new tag, and *Save Rule* makes it. *Send to Connections* lists that tag by its name too, so you can check a connection for it before it exists, and *Save Rule* makes the tag first and then sends it to each connection you checked. A starter's tag that you archived shows there as archived, and *Save Rule* brings it back. Nothing is made or brought back before the rule saves, so *Cancel*, *Empty Rule*, or a save that is refused or fails leaves your tags as they were.

*Edit Rule* shows a tag you archived after the rule was saved by its name, and says under *Output Tags* that the tag is archived. The rule keeps that tag through every save, *Enable All*, and its *On* switch, but gives it to no title and takes it from none while it is archived. Restore the tag from the *Archived* list on {page:Settings.Tags}, and the next {task:15411cb5} run applies the rule to every title again.

| Part | What it decides |
|---|---|
| *Name* | The rule's name on the page. |
| *Enabled* | Turns the rule on. When the switch is off, the rule is kept but does not run. |
| *any file*, *every file*, or *no file* | The sentence's first choice decides whether a title matches from its files: when one of the files the rule looks at meets the conditions, when each of them does, or when none of them does. |
| The extensions | The field in the sentence holds the files the rule looks at, by their extensions, such as `mkv`, or by an extension group, such as `@video`. Left empty, the rule looks at every file. |
| The conditions | The same rows as the table's filters, with their column, track, operator, value, and *And/Or*. |
| *leave the tag on* or *take the tag off again* | The sentence's last choice. With *leave the tag on*, the rule tags matching titles and never removes the tag, and its *Mode* on the *Auto Tagging* page reads *Add only*. With *take the tag off again*, the rule also removes the tag when a title stops matching, and its *Mode* reads *Maintain*. |
| *Output Tags* | The tags the rule gives. A tag taken off this list comes off the titles the rule gave it to as soon as you save. |
| *Send to Connections* | One box for each output tag and each Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby connection that is on. |

![An Auto Tagging rule that tags 4K titles by file name](shot:auto-tagging "Preview Matches shows the titles a rule would tag before you save it.")

The field takes the same extensions and groups as the extension fields of {page:Settings.Scanning}, and the *Extension Groups* section there lists the groups, such as `@video`, `@audio`, and `@disc`. A file whose extension isn't in the field is no part of the rule. It doesn't match, it doesn't count against *every file*, and it doesn't leave its title undecided when MediaInfo hasn't read it. So a rule on subtitle tracks with `@video` looks only at a title's videos, and the cover image or the subtitle file beside them doesn't change what it decides. A new rule starts with `@video`. A rule whose field is empty looks at every file. *Save Rule* refuses a word that isn't an extension, such as `*.mkv`, and a group Tabularr doesn't have, and says why.

*Preview Matches*, in the bar under the conditions, lists the titles the rule would tag, and skips any condition you haven't given a value yet. The bar keeps the last count, and once you change the sentence or a condition, it says that the count is from before the change until you press *Preview Matches* again. Nothing in the preview is saved. The line under the count names the files the rule looks at, such as "among the @video files". *Edit as JSON* shows the conditions as text. *Save Rule* saves it. *Save Rule* refuses a condition with no value, and one that compares two fields, which only a filter can do.

A tag you remove from a title stays off, because that title is then excluded from the rule, and so does a rule's tag that is removed in a connection. Excluding a title from a rule takes the rule's tags off it, here and in every connection the tags are sent to. When you delete a rule, or take a tag off its *Output Tags*, the tags it gave stay on their titles. Remove them from the titles if you want them gone.

With *no file*, a title waits as undecided while MediaInfo hasn't read one of the files the rule looks at, because that file may be the one that meets the conditions.

### When a rule runs

A title a library scan finds gets its rule tags when that scan ends. The scan runs each rule over the titles it found or changed, and no others, so it costs little. It takes a moment even on a large library.

A saved rule, a rule turned on, and a change of its conditions apply to the whole library at the next {task:15411cb5} run, and *Run Now* applies a rule at once.

A rule's tag reaches the connections it is sent to at the next {task:15411cb5} run, which also runs after *Scan & Update* for a connection that syncs its tags with Tabularr. A plain library scan sends nothing to a connection. A tag is not sent to a series, movie, or artist ID that names another title there now, as it can after the database of Sonarr, Radarr, or Lidarr was restored from a backup. The tag waits, and its line asks you to run {task:df67aee3}, which reads every title there again.

### Sending to connections
<!-- earlier name: Sending to Sonarr, Radarr, and Lidarr -->

*Send to Connections* lists each output tag with each Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby connection that is on, the same connections *Link a Connection Tag* lists in the tag's own editor. A checked box links the tag to that connection's tag *Both Ways*, the link the tag editor makes, so nothing has to be linked by hand first. The link appears under *Linked connection tags* on the tag's row, in the tag's editor, and in the count of that connection on {page:Settings.Tags}. Each line says what the box does:

| The line | What happens |
|---|---|
| Sent as the linked connection's tag | The tag already goes to the linked connection. Clearing the box sets the link to *Pull*, so it stops sending. |
| Links to the linked connection's tag | The linked connection has a tag of that name, and checking the box links to it. |
| Creates the linked connection's tag | The linked connection has no tag of that name, and the first title sent creates it. Sonarr, Radarr, and Lidarr get it in lowercase with dashes, such as `needs-subs`. Plex, Jellyfin, and Emby make it under the tag's own name when the first title gets it. |
| Linked to the linked connection's tag, which only pulls | Checking the box makes the link send too. |

A rule never sends a tag to Sonarr, Radarr, or Lidarr while one of that connection's own auto tagging rules adds it, whether or not that rule also removes it. The two rules would undo each other's changes on every sync. Plex, Jellyfin, and Emby have no auto tagging rules, so nothing stops a send to them. That box is off and locked, and its line names the linked connection's rule. A link that sent the tag before the linked connection's rule appeared stops sending this rule's tag, and the page marks the rule *Send Stopped*. A tag you add to a title by hand is still sent.

The check uses the linked connection's rules as {task:15411cb5} last read them. When you change or delete the linked connection's rule, the next run reads the change, and the send starts again on its own.

### Example rules

Each rule below is an example to copy. Make the tag first, then a rule with the conditions shown.

#### Remux by file name

Tags every movie or series with a file whose name says REMUX. *contains* makes no difference between capitals and small letters.

| Column | Operator | Value |
|---|---|---|
| File › *Filename* | *contains* | `remux` |

In the sentence: *any file*, `@video`, and *take the tag off again*, so the tag goes when an upgrade replaces the remux. A disc image is no remux, so the rule leaves out `@disc`.

#### Dolby Vision from the video track

Tags a title with a Dolby Vision video track, read from the file itself. A Dolby Vision file with an HDR10 fallback reads "Dolby Vision / SMPTE ST 2086", which *contains* still finds.

| Column | Operator | Value |
|---|---|---|
| Video › *HDR Format* | *contains* | `Dolby Vision` |

In the sentence: *any file* and `@video, @disc`, because a disc image, such as an ISO file, holds the same tracks as a video. The same rule with `SMPTE ST 2094 App 4`, the name MediaInfo gives HDR10+ metadata, finds HDR10+ files, and finds them in a file that holds Dolby Vision too.

#### No English subtitles

Tags a title with a video file or a disc image that has no English subtitle track that is not forced. A forced track doesn't count, because it only covers the lines spoken in another language.

| Column | Track | Operator | Value | And/Or |
|---|---|---|---|---|
| Container › *Video Count* | *Any* | `≥` | 1 | And |
| Subtitle › *Language Normalized* | *No Track* | `=` | *English* | And |
| Subtitle › *Forced* | *No Track* | `≠` | *Yes* | |

In the sentence: *any file* and `@video, @disc`. The two rules on *No Track* look for a file without the track, rather than for a file with another track: a file matches when none of its subtitle tracks is English and not forced. *Language Normalized* reads *English* for every English tag, such as `en`, `eng`, `en-US`, and `en-GB`, where *Language* holds the tag as the file has it, so `en` there misses `en-US`. *Forced* `≠` *Yes* counts a track whose file doesn't say whether it is forced, such as a TV recording's closed captions, as English subtitles. `@video, @disc` keeps a music album out, because it has no video and so needs no subtitles, and it leaves out a subtitle file and a cover image beside a video, which MediaInfo doesn't read. `@disc` takes in a disc image, such as an ISO file, whose subtitle tracks MediaInfo reads as it reads a video's. *Video Count* leaves out a file with a video extension that holds no picture. A video MediaInfo has read and that has no subtitle track has no English subtitles, so it is tagged. A video MediaInfo hasn't read yet leaves its title undecided until it has. A series is tagged when one of its episodes has no English subtitles, so the tag says which series to look at. These are the rules of the No English Subtitles [filter template](../media-table/filters.md), so the tag and the filter find the same titles.

Most starters about a video's picture, sound, or subtitles look at `@video, @disc`. Remux by File Name and Wrong Media Server Match look at `@video` alone, because a disc image is no remux and a media server doesn't match one to an episode.

#### A media server shows another episode
<!-- earlier name: A wrong Plex episode match -->

Tags a series where a media server shows a file as another episode than the one its name says.

| Column | Operator | Value | And/Or |
|---|---|---|---|
| Plex Episode / Track › *Episode Match* | `=` | *Shows Another Episode* | Or |
| Jellyfin Episode / Track › *Episode Match* | `=` | *Shows Another Episode* | Or |
| Emby Episode / Track › *Episode Match* | `=` | *Shows Another Episode* | |

In the sentence: *any file* and `@video`, because a media server doesn't match a disc image to an episode. A server you haven't connected has no *Episode Match* to read, so the rule looks at the ones you have. *Not Matched* finds the files a server hasn't matched at all.

A rule you added as Wrong Plex Match, which looked at Plex alone, looks at every media server after the update, as long as you haven't changed it. It keeps its tag, and the first update that changes the rule also names it Wrong Media Server Match, unless another rule has that name. A rule you changed stays as you left it.

#### A season with missing episodes

Tags a series with a season that is missing episodes, counted against the episodes Tabularr knows the season has.

| Column | Operator | Value |
|---|---|---|
| Calc: Season / Disc › *Entries Missing* | `>` | `0` |

In the sentence: *any file*, an empty extensions field, because the rule asks about a title's seasons rather than its files, and *take the tag off again*, so the tag goes once the season is complete.

#### A tag that follows a Sonarr tag

Gives a title here a tag whenever Sonarr's title has one of its tags, such as one a Sonarr list or its own auto tagging gave it. Another rule, a filter, or a style can then use the tag here.

| Column | Operator | Value |
|---|---|---|
| Media Manager Title › *Tags* | `=` | `anime` |

In the sentence: *any file*. Don't check Sonarr under *Send to Connections* for this rule, because the tag comes from Sonarr. A rule can also read a tag here with Title › *Tags*, so one rule's tag can start another. A rule can't read the tag it gives, and two rules can't each read the other's tag.

### What a rule can't decide

A title whose data isn't enough to decide a rule is left as it is, such as a title with a file MediaInfo hasn't read yet when the rule asks about tracks, or a title with a file whose value the rule reads Tabularr is working out again after an update, such as a track's *Language Normalized* or the video's bitrate. The preview names that reason as "Tabularr is working out again a value the rule reads from a file of the title", says how many of its unknown titles wait for such a value, and the title is decided once the value is worked out. A file MediaInfo has read is decided: one with no subtitle track has none, so a rule that asks for no English subtitles matches it. A file outside the rule's extensions never leaves a title undecided. A title whose files the rule looks at are all missing from disk, such as while a drive is unplugged, is left as it is too, so a rule never takes its tag off because a file went missing. A rule whose extensions name a group that was deleted leaves every title it doesn't match undecided, and says why, until you change the extensions in its sentence. A rule that a [missing value matches](/manual/media-table/filters#files-with-no-value), such as *Studio* `≠` "Netflix" or *Studio* *is empty* on Plex's titles, does count as decided, and gives its tags to a title Plex doesn't have. Add *is not empty* to the rule to leave such a title alone.

A condition on a service you have no connection to [matches nothing](/manual/media-table/filters#a-service-with-no-connection), so every title the rule doesn't match stays as it is until that service is connected, and a rule on *no file* doesn't tag any title. A condition that [can't be read](/manual/media-table/filters#a-rule-that-cannot-be-read) works the same way.

### A rule that waits

A rule that {task:15411cb5} couldn't read waits with its titles and is named in that run's result. The first run after you fix it covers the titles that waited.

A rule an [import](#export-and-import) adds arrives turned off. Check its conditions here and turn it on.

## Tag sets

A tag set is a bundle of tags and the *Auto Tagging* rules that give them: each tag with its group, color, icon, and whether the *Media Panel* shows it. You can add one that comes with Tabularr, or one from a file, such as a set you copied from [presets.tabularr.com](https://presets.tabularr.com), and share your own the same way.

<!-- fold What can a set never carry? -->
A set holds no connection, no link to a Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby tag, no send, no safety policy, and nothing that names one of your libraries or folders. Tabularr refuses a set that holds any of these, and says which part, before it shows you anything of it. A rule that matches a part of a folder's name, such as *anime*, is fine.
<!-- /fold -->

*Tag Sets* opens from the left column of {page:Settings.Tags}, under *Auto Tagging*. It is the same browser as *Templates* in a [preset builder](/manual/media-table/columns#browse-presets). *Included* holds the sets that come with Tabularr, such as *Starter Rules*, and *Online* the sets people shared on [presets.tabularr.com](/manual/media-table/columns#presets-from-the-website), with their stars. Each card shows a set's tags as chips and how many rules it brings. Search, sort, narrow by category, or switch between *Expanded*, *Compact*, and *List*.

Open a set to see all of it. *Tags* lists each tag with its group and the rules that give it. *Preview* counts, as soon as you open it, how many of your titles each rule would tag if it were on. The count runs on the server Tabularr runs on and sends nothing anywhere. *JSON* is the set as a file.

*Import…* opens the review. Its top counts the new tags, the new groups, the rules, which each arrive turned off, and the names you have already. Below them it lists each tag as *Tags* does, with *New* beside a group the set brings, and a line at the end says where the set comes from. Nothing is saved until you choose *Add Tag Set*.

1. A tag name you already have comes first. Choose *Use Yours* to give the set's rules your tag, which keeps its own color, icon, and group. Choose *Rename* to add the set's tag under another name, which the review fills in.
2. A group of the same name as one of yours is used rather than a second one.
3. Every rule arrives turned off. A rule whose name you already use gets a number, and its row says the name it is saved under.

*Add Tag Set* adds them and opens [Auto Tagging](#the-auto-tagging-page), where *Preview* in a new rule's menu shows the titles it would tag. Nothing is tagged until you turn a rule on, and nothing is sent to a connection until you check it under *Send to Connections* in the rule, or link the tag.

*Import from File…* takes a set you downloaded or copied. Paste it or choose *Load from File…*, then *Review*. A tag set file is at most 2 MB, and a larger one is refused with its size before Tabularr reads it.

*Export Tag Set…* writes a set of your own. Name it, check its rules, and add any other tags it should carry. Each rule brings the tags it gives, and each tag its group. A rule that reads one of your libraries or your tags is left out, and a note above the result says which. *Copy to Clipboard* and *Download File* get the result, and they ask you to pick at least one tag or rule when you press them with nothing picked. On a server with no rule and no tag yet, the dialog says how to make one first.

*Share…* in *Export Tag Set…* takes the set to presets.tabularr.com's form, as [Share a preset](/manual/media-table/columns#share-a-preset) does for a preset:

1. It checks the set.
2. It asks what the set does, its category, and its license.
3. It opens the website's form in a new tab.

Nothing leaves until you press *Send* there.

“Send to My Tabularr” on a tag set's page on presets.tabularr.com opens this page with the set's review, the same review as *Import from File…*. While {setting:ui.online_presets} is off, Tabularr first asks whether to ask the website for the set.

## Safety policies

A policy stops tasks from changing the files of titles that have one of its *Protected Tags*. It applies however a task starts: from a page, a schedule, a trigger, a script, the API, the command line, or a retry, and even in a run that was queued before you added the policy.

*New Policy* on the *Safety policies* page opens the *New Safety Policy* dialog, where you give the policy a *Name*, choose its *Effect*, and pick its *Protected Tags*. *Edit Policy* in a policy's menu opens the same dialog as *Edit Safety Policy*.

| *Effect* | What it stops a task from doing |
|---|---|
| *Block Move to Trash* | Moving a file to the trash with nothing made from it in its place, as {task:cb0081ea} and {task:b03d51b3} do. A conversion or another task that writes a new version of the file still runs. |
| *Block All File Mutations* | Changing, renaming, moving, or trashing a file |
| *Require Dry Run for Mutations* | The same changes, while *Dry Run* is off |

| A run that | What happens |
|---|---|
| Names a protected file, or the title's folder or one inside it | Doesn't start, and the message names the policy |
| Covers more, such as a library or every file | Skips each protected file and goes on with the rest. The result counts them as "protected by" the policy, and each file's line names it. |

A dry run skips the same files the real run would, so only *Require Dry Run for Mutations* lets one go ahead. A file in a protected title's folder is protected even if no scan has read it yet. {task:79c42c09} leaves a folder that contains a protected file where it is.

Every effect also stops a file from being replaced by another one, which happens when:

- an upload would take its name
- an extracted track or subtitle would take its name
- a renamed subtitle would take its name
- exported artwork would take its name
- a restore or an upgrade would move it to the trash

Adding a file next to it is allowed. A task that changes no file is never refused. With *Enabled* off, the policy is kept but not applied.

## Workspaces

A workspace opens the {page:MediaTable} on one tag's titles, with its own *Columns*, *View*, and *Style Presets*. [Hidden presets](../media-table/columns.md#hide-a-preset) are offered too, at the end and marked *Hidden*, while *All Styles* leaves hidden styles out. A tag can have only one, so *Create Workspace* in a tag's menu becomes an edit once it exists. A blank *Name* becomes the tag's name followed by *Workspace*.

## Export and import

*Export Configuration* writes your tags as JSON. *Everything* includes the tags, their groups, rules, policies, connection links, sync settings, and skipped connection tags. *Only the Tags I Pick* includes each picked tag with its group, its connection links, and every rule or policy that assigns or protects it. Which titles have a tag isn't exported. *Copy to Clipboard* and *Download File* get the result.

*Import Configuration* reads that JSON from a file or the text box. The JSON is at most 2 MB, as with every *Load from File…* in Tabularr, and a larger file is refused with its size before Tabularr reads it. {page:Settings.Backups} includes the same data in a settings file. An import:

- adds new tags, and leaves a tag, group, rule, policy, or link that already exists here as it is
- leaves out a rule whose conditions can't be read, and one that names a library this install doesn't have, and names each
- brings a rule that is an unchanged copy of a starter rule as an earlier Tabularr shipped it as that starter reads now, so a file from before an update doesn't bring back the older rule
- turns off every rule it adds, whatever the file says, because the next {task:15411cb5} would apply it and could send its tags to your connections. The message names each one. Check its conditions under [Auto Tagging](#auto-tagging) and turn it on there, and the next run covers every title.
- brings a safety policy on or off as it is in the file, because it protects files
- gives a connection still on its default sync settings the file's, and its own schedule arrives turned off, for you to turn on under {page:Settings.SystemSchedules}
- gives each connection link to the connection with the same name and type, and leaves out and names a link with no such connection

A Sonarr, Radarr, or Lidarr link keeps the connection tag name the file gives it, so when that connection names the tag's number otherwise here, the link arrives stopped and waits for *Keep New Name* or *Link Another Tag*, as [A link that stops](#a-link-that-stops) says.

## Sync settings

Each connection has its own *Sync Settings*, which apply to the connection tags that aren't linked yet. A link you already have keeps syncing even on *Off*, and the connection's card says when that sync failed.

| Setting | What it decides |
|---|---|
| *Mode* | *Off* makes no new links. *Review* waits for you to accept each new tag. *Automatic* imports each one. |
| *Direction* | Pull only reads from the linked connection. *Both Ways* also adds the tag in the linked connection to its titles that have it here, for the links the sync creates from now on. |
| *Schedule* | By default it runs after a scan that refreshes titles from that connection. *Own Schedule* runs at its own interval. |
| *Tags* | *All*, *All Except*, or *Only Matching*, with the filters that decide which. |
| *Separators* | Dashes and underscores become spaces in a new tag's name. |
| *Smart Case* | Familiar spellings such as iPhone and AMZN, with initial capitals for other words. |
| *Uppercase Abbreviations* | Also writes unknown two- or three-letter words with no vowel in capitals. |
| *New Tag Color* and *New Tag Icon* | *None*, *Random*, *Follow Group*, or the one you select. Selecting a color or an icon in the grid chooses *Color* or *Icon*, and choosing *None*, *Random*, or *Follow Group* clears the grid's selection. |
| *Media Panel* | Whether new tags are *Shown* or *Hidden*. Existing tags keep their setting. |
| *Link Same-Named Tags* | A new tag is linked to the tag another connection links to, or used to, under the same name, or else to an unlinked tag here with that name. Names must match exactly, apart from capitals. |
| *Deleted in*, with the connection's name | *Archive the Tag*, *Keep the Tag*, or *Delete the Tag*. The link is removed, and the titles keep the tag. A tag that another link still uses is kept, and *Delete the Tag* archives one that something else still uses. In Sonarr, Radarr, and Lidarr this applies when a tag was deleted and a tag of the same name was made again under a new number. A number that is simply gone stops its link instead, as [A link that stops](#a-link-that-stops) says. |

*Name Preview* shows three of the linked connection's tags with the options above applied. These naming options only apply once, when a tag is created, so your later edits stay until you reapply the options.

On a new install, before the first library scan or the first sync, Tabularr has not read the connection's tags yet, so *Name Preview* says so and offers *Read Tags Now* (*Read Labels Now* for Plex). It reads the tags once in the background and imports none of them, whatever *Mode* is set to, and the run shows on the {page:Tasks} as a preview of {task:15411cb5}. When it ends, the names, the counts, and the preview fill in. When the last read failed before it read any tag, such as when the connection did not answer, *Name Preview* says that Tabularr could not read the tags when it last tried, gives the reason, and offers *Read Tags Now* again. Which titles carry each tag is counted once a library scan has found them, so before the first library scan each tag counts no titles.

## Sync preview

*Preview* in *Sync Settings* shows what the unsaved settings would do, without writing anything. It counts:

- the new tags
- the tags linked by name
- the skipped tags
- the titles the new tags would be turned on for

Its lists show the tags themselves. *Back* returns to the settings, and nothing changes until you save.

Switching a connection on from *Off* opens this preview first, because the first sync can make the most changes.

## Pitfalls and quirks

A tag waiting for a Plex, Jellyfin, or Emby connection that is paused because it answers as another server, as [Connections](connections.md#a-media-server-that-answers-as-another-server) says, is not sent until you clear or keep that data, and the wait spends none of its tries.

Links added or removed in *Edit Tag* apply at once. *Cancel* closes the dialog but doesn't undo them.

A tag created in Sonarr, Radarr, or Lidarr is lowercase with dashes, such as `keep-forever`, so its name there can be different from its name here.

Plex, Jellyfin, and Emby tag a music album itself, so two albums of one artist can carry different tags there. Lidarr tags the artist instead, so a tag you give one album there reaches the artist. When a tag is linked to Lidarr and to Plex, Jellyfin, or Emby, the albums keep their own tags: once you give the tag to one album of an artist, here or in one of those servers, Lidarr's tag on that artist puts it on no other album of the artist. A tag you add to an artist in Lidarr still reaches every album of that artist, here and in the servers. To take a tag off an artist's albums, remove it in Plex, Jellyfin, or Emby, because Lidarr gets it back while an album there carries it.

Jellyfin and Emby keep on each title the spelling a tag was saved with, so Tabularr sends a tag the server has already in the server's own spelling, and a new tag as you typed it. Jellyfin's tags also include the keywords it reads from TMDB, which can run to thousands, so set the connection's *Tags* to *Only Matching* in its [sync settings](#sync-settings) before you set its *Mode* to *Automatic*.
