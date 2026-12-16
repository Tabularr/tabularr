---
covers:
  - src/MediaManager/MediaManagerTitleEditor.php
  - src/MediaManager/MediaManagerTitleEditors.php
  - src/MediaManager/MediaManagerTitleEditService.php
  - src/MediaManager/Models/MediaManagerTitleEditConnection.php
  - src/MediaManager/Models/MediaManagerTitleEditOutcome.php
  - src/MediaManager/Models/MediaManagerTitleEditTarget.php
  - src/Connections/Servarr/Services/ServarrTitleEdits.php
  - src/Connections/Servarr/Models/ServarrTitleEditField.php
  - src/Web/Views/partials/title-edit-dialog.php
  - web/assets/js/app/title-edit-modal.js
---

# Media manager title edit

Edit Title changes a title's own settings in Sonarr or Radarr from the detail panel, the way
each app's Edit dialog does. Save writes to the app at once and reports what the app kept,
including any tag one of its auto tagging rules added or removed because of the change.

## Where it opens

The Edit submenu of the detail panel's title commands lists one "Title in {connection}…" row per
connection that holds the title, after Title Tags. A connection holds the title when it
is an enabled, undeleted Sonarr or Radarr connection with a `mediamanager_titles` row that has
a `remote_id` for the title. The panel puts the list on the menu container as
`data-title-edit-connections`, so the menu needs no request of its own.

- Lidarr has no entry. A title here is a Lidarr album, and Lidarr's matching dialog edits the
  artist.
- The right-click menu and the media manager chip have no entry.
- A sync links a title's folder to the one connection its library path names, and moving the
  library to another connection replaces the old connection's row. A title therefore lists one
  entry, and a second appears only while two rows exist. Each entry edits its own instance.
- A copy of a series in a second root folder keeps the series' ID, so its menu lists the entry
  too. When the app holds the item at another folder, the dialog opens with its error line,
  "{App} holds {series|movie} {id} at "{folder}", which is another folder than "{title folder}".
  Open Edit Title from the title in that folder.", and a Save sends nothing.
- A title that moved while the app did not answer owes the app its new folder. The form's read
  sends that folder first, as [CONNECTIONS.md](CONNECTIONS.md) says, so the title opens its
  form rather than the error line.

| Route | What it does |
|---|---|
| `GET /partials/title/{id}/edit?connection_id={c}` | Reads the item past the cache and renders the dialog. An app that cannot be reached renders the dialog with its error line and Close. |
| `POST /ui/title/{id}/edit?connection_id={c}` | Saves the posted `changes` and answers `200` with no body and the `titleEditSaved` trigger, or `422` with the reason. |

The port is `App\MediaManager\MediaManagerTitleEditor`, served by
`App\Connections\Servarr\Services\ServarrTitleEdits` for Sonarr and Radarr. The web layer reads
it through `MediaManagerTitleEditService` and holds no Sonarr or Radarr switch.

## The rows

The adapter decides which rows a type has from `ServarrTypeMeta::$titleEditFields`, and a row
whose record key is absent from the item is not shown. The test is on the record, never on a
stored version.

| Row | App | Record key | Control | Shown when |
|---|---|---|---|---|
| Monitored | Sonarr, Radarr | `monitored` | Switch | Always |
| New seasons | Sonarr | `monitorNewItems` | All seasons, None | The item carries the key |
| Use season folders | Sonarr | `seasonFolder` | Switch | Always |
| Quality profile | Sonarr, Radarr | `qualityProfileId` | `GET /qualityprofile` | Always |
| Series type | Sonarr | `seriesType` | Standard, Daily, Anime | Always |
| Minimum availability | Radarr | `minimumAvailability` | Announced, In cinemas, Released | Always |
| Metadata language | Sonarr | `language` | `GET /language` without Original and Unknown | The item carries the key, which is Sonarr 5 |
| Episode order | Sonarr | `seasonType` | The item's `seasonTypes` | The item carries `seasonTypes`, which is Sonarr 5 |
| Path | Sonarr, Radarr | `path` | Read only, with Move Title | Always |
| Tags | Sonarr, Radarr | `tags` | Read only, with Edit Title Tags | Always |

- A select whose current value no option names, such as a language of Unknown, lists that
  value too, so it shows what the app holds.
- Episode order is locked with its reason as the hint when the series lists no order, or
  when `statistics.episodeFileCount` is above zero.
- The Path row shows the app's path as a read-only field with a lock, and "Folder here" under it
  when the connection's path mapping names a different folder.
- The Tags row shows "Auto tagging rules in {connection} can change this title's tags when you
  save." when `mediamanager_auto_tag_rules` holds a rule for the connection. The app never
  evaluates a rule, so the line does not say which tag changes.
- The footer carries [Delete Title](../site/content/manual/manage-tasks/delete-title.md) on the left, and Cancel, Move Title, and Save on the
  right. Move Title shows only when the form has a Path row and the title has a folder here. Move
  Title, Edit Title Tags, and Delete Title close this dialog and open their own dialogs for the same
  title.

## Save

The controls carry no `name`. `app/title-edit-modal` writes the fields that differ from the
rendered values into `changes`, a JSON object of field key to a bool for a switch or an option
value for a select, and Save stays disabled while it is empty. A locked control is never sent.

The request releases the session lock first, because a Save can wait on the app. The adapter
then works in this order, and stops at the first refusal.

1. Every key must be a writable row of the connection's type, with a bool for a switch and a
   string for a select. Anything else fails the Save before any request.
2. It reads the item again past the cache. A row the fresh item no longer shows fails the
   Save.
3. It checks each select against what the app offers. A quality profile must be a number. A
   language must be in `GET /language`, and Original or Unknown only as the value the series
   already holds. An episode order must be one the series lists, or the one it holds. A
   failed check is a field error, "Choose one of the {row} options.", and nothing is written.
   A fixed option goes as sent, and the app refuses an unknown one.
4. It sets the changed keys on the fresh record and leaves every other key as the app holds
   it, so a change made in the app while the dialog was open survives. The tags go as read.
5. It sends the whole record to `PUT /api/v3/{series|movie}/{id}?moveFiles=false`. When the
   episode order changes, the same record goes to `/api/v5/series/{id}` instead, because the
   v3 route keeps the stored order. There is no retry on the other route.
6. A change of series type, metadata language, or episode order makes Sonarr queue its own
   `RefreshSeries` of the series. The adapter finds it in `GET /command`, waits for it for up
   to `SERVARR_TITLE_EDIT_REFRESH_WAIT_SECONDS`, 20 s, and reads the item again past the
   cache. That read replaces the `202` body. The lab measured about 1 s per wait.
7. It compares each sent field with the answer, and the answer's tags with the fresh read.
   It also reports the value the app holds for every writable row the answer shows.

A `400` in either of the app's two shapes, a rule failure list or a problem details object,
becomes field errors keyed by row, and the rest goes to the footer. The app stored nothing.

| Outcome | What the dialog does |
|---|---|
| Kept in full | Every field kept and no tag changed. The dialog closes and the detail panel reloads. |
| Kept with changes | A field the app did not keep, a tag its rules changed, or a refresh still running when the wait ran out. The dialog stays open on the saved state with a line for each above the rows. Every control shows the value the app holds, and Cancel becomes Close. The detail panel reloads. |
| Refused by the app | Each field error sits under its row, and the footer says "{connection} did not save the changes." The person's values stay. Nothing here changes. |
| Failed | The app could not be reached, or the title, the connection, or the changes do not qualify. The endpoint answers `422`, the footer shows the reason, and nothing here changes. Nothing is queued for retry. |

The result lines read:

- "{connection} kept {row} as {value}."
- "{connection} added the tag {tag}. Rule {rule} adds it to titles it matches."
- "{connection} removed the tag {tag}. Rule {rule} removes it from titles it does not match."
- "{connection} is still refreshing this title, so its values can still change."

A tag line names every rule in `mediamanager_auto_tag_rules` that holds the tag, and for a
removal only the rules that remove tags automatically. A tag no stored rule names gets the
line without the rule sentence, because the stored rules are refreshed once a day.

## Tags and auto tagging

The single-item update in both apps runs the auto tagging rules before it saves, and rules
match on fields this dialog edits, such as the quality profile and the series type. A Save
that sends no tag change can therefore add or remove tags. A rule that removes tags
automatically also strips its tag from a title it does not match, even when the request
carries it. Editing tags is Edit Title Tags' job, and this dialog never sends a tag list of its
own.

## What changes here

After a Save the app stored, `MediaManagerTitleEditService` updates the rows here from the
answer, in this order. Each step logs its own result, and a failed step does not fail the
Save, because the app holds the values and the next sync repairs the rows.

1. `monitored`, `quality_profile`, `metadata_language`, `episode_order`,
   `episode_order_name`, and `series_type` on every row of the remote item on that connection.
2. `tags_json` through the tag mirror, when the answered tag IDs differ from the stored ones.
3. The inbound tag pull, scoped to the title and the connection. The title's tag lane follows
   the app where tag sync for that connection is on and the tag is linked. With sync off, the
   lane does not change.

The controller then publishes `TitleTagsChangedEvent` on the title tags topic and sends the
`titleTagsChanged` trigger, which refresh the media table and the tag strips. The dialog
reloads the detail panel, because its media manager chip reads the row step 1 updated. A
refused or failed Save publishes nothing.

## Read-only library access

The dialog opens and saves while library access is read only, because it changes no file.
Move Title and [Delete Title](../site/content/manual/manage-tasks/delete-title.md) are disabled in the dialog and in the menu, with the read-only
reason as their tooltip. The dialog says so above its fields, and the menu ends with Change
Access, both linking to the switch.

## Why it works this way

- Tags are read only here. A second editor of app tags would have to repeat the rule warnings,
  the change here that a removal makes, and the hides that Edit Title Tags does, or leave tags
  the sync puts back.
- The path is read only, and Move Title moves the files. Letting Sonarr or Radarr move them
  would bypass `FileTransfer`, the trash, the read-only gate, and the task log, and a path change
  with no move points the app at a folder that does not exist.
- Lidarr has no dialog. Its matching dialog edits the artist, which changes every album of
  that artist, and that needs its own entry point and wording.
- A Save waits for the `RefreshSeries` Sonarr queues. That refresh saves the copy of the series
  it loaded when it began, so reporting from the `202` body would describe values the refresh
  can still change, and the rows here would hold values Sonarr no longer has.
- Metadata language leaves out Original and Unknown, as Sonarr's own dialog does. Sonarr 5
  stores either from the API, and has no metadata for them.
- Monitored on the title changes no season or episode flag. Sonarr sets every episode of a
  season to its season's flag only when the season's flag changes, which this dialog never
  sends.
