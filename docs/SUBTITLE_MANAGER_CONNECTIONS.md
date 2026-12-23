---
covers:
  - src/Connections/Bazarr
  - src/MediaProcessing/Subtitles/Downloads
  - src/Tasks/SubtitleChecks/SubtitleDownloadDuty.php
  - src/Tasks/System/AskSubtitleManagerSystemTask.php
  - src/Web/Services/NewSubtitleRequests.php
  - src/Web/Services/SubtitleManagerTriggerWebhook.php
---

# Subtitle manager connections

A subtitle manager is an app that downloads subtitles for the videos a media manager holds, from
subtitle providers on the internet, and writes them beside the videos. Bazarr is the subtitle
manager Tabularr connects to, through the adapter in `App\Connections\Bazarr`. Tabularr reads
what Bazarr recorded of each download, so the New Subtitles page shows the provider and the score
of a subtitle and what Bazarr's own sync moved, writes Tabularr's trigger into Bazarr's webhook, so
Bazarr tells Tabularr of each subtitle it writes, and sends Bazarr the page's Delete and Blacklist
and Ask Bazarr to Sync. [CONNECTIONS.md](CONNECTIONS.md) has the ports, and
[SUBTITLE_MANAGER.md](SUBTITLE_MANAGER.md) is Edit Subtitles, which has nothing to do with this role
but its name.

The role is `ConnectionRole::SubtitleManager`, labeled Subtitle manager, and the connection dialog
lists the family right after Media managers. A family of subtitle providers, such as
OpenSubtitles, would be a role of its own, and none is built.

## The role and the adapter

Every port names what it does, not Bazarr, so a second subtitle manager implements the same ports.

| Port | What it does | Bazarr's service |
|---|---|---|
| `ConnectionTester` | The Test button and the background monitor, through `GET /api/system/status`, which answers `bazarr_version` | `BazarrConnectionTester` |
| `ConnectionDetector` | Found Services in the dialog and Setup's Connections step, at port 6767 | `BazarrDetector`, which reads the page title Bazarr's web page carries |
| `SubtitleDownloadHistory` | What the history recorded for one subtitle, with the sync that followed the download | `BazarrDownloadHistory` |
| `SubtitleRejection` | Deletes a subtitle it downloaded, keeps it from being downloaded again, and searches for another | `BazarrSubtitleRejection`, through `POST /api/episodes/blacklist` and `POST /api/movies/blacklist` |
| `SubtitleResync` | Syncs a subtitle it downloaded with the video's sound, and reads whether that sync ended | `BazarrSubtitleResync`, through `PATCH /api/subtitles` with the action `sync`, and `GET /api/system/jobs` |
| `SubtitleManagerFollows` | Which of Tabularr's Sonarr and Radarr connections the service's own settings name | `BazarrFollowedManagers` |
| `SubtitleManagerWebhookSetup` | Reads and writes the one webhook address the service calls after it writes a subtitle | `BazarrWebhookSetup` |

`BazarrApi` sends every request with the key in the `X-API-KEY` header, which every route of
Bazarr 1.5.4 to 1.6 takes, so no URL names the key. A settings answer holds the keys of the Sonarr
and the Radarr that Bazarr follows, so it is never logged, and `BazarrFollowedManagers` answers
only the keys of Tabularr's own connections.

## The Sonarr and the Radarr a connection follows

Bazarr keys an episode by the Sonarr episode ID and a movie by the Radarr movie ID, so a subtitle
is found in its history by the IDs Tabularr holds for the video. The connection names the media
manager connection it follows for each kind, in its stored `follows`, keyed by the kind's
value, `series` and `movie`.

- A kind the map leaves out follows what Bazarr's own settings name. The dialog shows it as As Set
  in Bazarr, and a passing Test fills it with the connection those settings name, matched by the
  key first and then by the host and the port. When two of Tabularr's connections of the kind
  hold the same key, as a copied Sonarr does, the one whose host and port match as well is chosen,
  and the first of them otherwise.
- A blank key follows no connection, which the dialog shows as None, and the history is then
  searched by the subtitle's path alone.
- The connections table shows the followed connections in the Bound To column, because a
  subtitle manager binds to no library path, and As set in Bazarr while no Test has filled them
  in.
- `ConnectionTypeDescriptor::$followsKinds` declares the kinds, and only a subtitle manager
  declares any.

## What Tabularr keeps of a download

`media_subtitle_downloads` in the main database holds one row per subtitle content hash, written by
`SubtitleDownloadRepository`, so the New Subtitles page shows the provider and the score while
Bazarr is down, and a subtitle renamed or moved keeps them.

| Column | What it holds |
|---|---|
| `outcome` | `found`, `other_ids` when the history lists the subtitle for a video whose IDs differ from those of the followed connection, or `not_listed` |
| `provider`, `score` | The provider and Bazarr's score, a percentage, for a found download |
| `matches_json`, `missed_matches_json` | What the subtitle matched and did not match, as JSON lists of Bazarr's words, such as `release_group` |
| `action` | `downloaded`, `upgraded`, `chosen_by_hand`, or `uploaded` |
| `sync_offset_ms`, `sync_scale` | What Bazarr's own sync after the download did, from the history's sync row (action 5) for the same subtitle path: the offset in milliseconds, positive for later, and the frame rate factor, 1 when it kept the speed. Both are null when no sync followed the download |
| `asked`, `read_at` | How many times the history was read for the subtitle, and when last |
| `connection_id` | The subtitle manager connection whose history the read came from. `SubtitleDownloadRecord` carries it with the connection's type, so a row names that subtitle manager whatever listed the row |

The history is never read inside the trigger's request, because Bazarr calls the trigger before it
writes the history row, and waits up to 30 seconds for the answer. No request of a page reads it
either, because a request that waits for another service holds one of the few web workers, and
two such requests leave every other page waiting. `SubtitleDownloadDuty`, a background duty of
the background runner, is the only reader.

- The duty reads in passes of at most `SUBTITLE_DOWNLOAD_READ_BATCH` rows, which it fills in this
  order: the rows a page asked for, then the subtitles Bazarr reported in the last hour that have
  no row yet or that the history did not list yet, which are asked about at most four times, 30
  seconds apart at the least, and then every other waiting subtitle file without a row that Bazarr
  reported or a scan or a library listing found, as
  `NewSubtitleSource::mayComeFromASubtitleManager()` says, the newest first. A scan's subtitle is
  read, because Bazarr calls no trigger after an upload, and a Bazarr without a trigger calls none
  after a download. A pass that was full is followed by the next after 2 seconds, and otherwise
  the duty looks every 5 seconds. Finding the waiting subtitles without a row reads every New
  Subtitles row, about a quarter of a second once the list holds 300,000 rows that all have one,
  so after a look that found none the duty looks for them again only after
  `SettingsRegistry::SUBTITLE_DOWNLOAD_UNREAD_IDLE_SECONDS`, five minutes, and meanwhile still reads at once what
  a page asks for or Bazarr reports.
- A pass asks each connection once, through `SubtitleDownloadHistory::downloadsOf()`.
  `BazarrSubtitleHistory::rowsOfAll()` reads the 200 newest rows of the whole history once for
  the episodes and once for the movies, and finds every subtitle of the pass in them first. Only
  a subtitle those rows do not hold has the history of its own episode or movie read, by the IDs
  Tabularr holds for the video. When Bazarr answers the history of one episode or movie with an
  error, such as HTTP 500, only that subtitle is left out and the pass goes on with the next,
  because the subtitle that fails would come first again at every pass and keep every subtitle
  after it unread.
- A pass holds the background runner, which counts as stopped when it has not checked in for 90
  seconds, so once `SubtitleDownloadDuty::PASS_SECONDS`, 20 seconds, have passed it starts no
  further request and leaves the subtitles it did not reach to the next pass, through the
  `SubtitleReadDeadline` that `downloadsOf()` takes. Without that time, a Bazarr that answers each
  request in 5 seconds holds the runner for 85 seconds in one pass, and the Schedules page shows
  the scheduler as not running once its check-in is 90 seconds old.
- The New Subtitles page draws a row that has no stored read with an hourglass and the subtitle
  manager's name after the time the row was listed, and the request that reads the facts of the rows, `NewSubtitleRows::readMissing()`,
  records those rows in `runtime.media_subtitle_download_asks` through
  `SubtitleDownloadRepository::ask()`, which is how the page tells the duty what a person is
  looking at. The duty deletes the asks of a pass when the pass stored a read of any of its
  rows. When it stored nothing, `SubtitleDownloadRepository::askAgainAfter()` moves each ask's
  `asked_at` five minutes ahead and ends the asks of rows that are gone, `asked()` takes only the
  asks whose time has come, and `ask()` leaves a waiting ask as it is, so a page drawn again does
  not ask a failing Bazarr again at once. The page reads the later time through
  `askedAgainAt()`, and such a row draws a warning sign in place of the hourglass, before the
  subtitle manager's name in the warning color, with a tooltip that says that Tabularr could not
  read the history, when it asks again, and that the Events page says why, because the words do
  not fit beside the time. The duty tells the open pages about those rows through
  `downloadsRead()` too, so each says it without a reload.
- After a pass the duty publishes `subtitles.downloads.read` through
  `NewSubtitlesNotifier::downloadsRead()`, which names the rows that have a stored read now, or
  the asked rows of a pass no subtitle manager answered, and the open page asks for those rows
  again, so each draws its source, or that Bazarr did not answer, without a reload. A pass that
  stored the reads of other rows names the asked rows it stored no read of too, such as a
  subtitle Bazarr failed on alone or one the pass had no time left for, because their asks
  ended, so a row that said when Tabularr asks again draws the hourglass and no time that has
  passed.
- A read that gets no answer stores nothing, so the subtitle is asked about again. A pass that
  stored nothing means that no subtitle manager answered, so for five minutes the duty reads only
  the rows a page asks for, and the background runner does not wait on a service that is away at
  every look. The time of that pass is kept in `runtime.media_subtitle_download_failures`,
  beside the asks, so a restart of the background runner within those five minutes keeps
  reading only the asked rows until the time the rows' tooltips say, and the first pass that
  stores a read removes it.
- The history's action numbers are 1 for a download, 2 for a manual choice, 3 for an upgrade, and 4
  for an upload, as Bazarr's own `HistoryIcon.tsx` names them. A sync, a deletion, and a
  translation are not downloads. A sync row, action 5, later than the download and for the same
  path fills the sync columns, read from the words "offset of N seconds and a framerate scale
  factor of F" that Bazarr writes into its description.
- `SubtitleSyncShift` says what a viewer notices of a sync: an offset under 50 ms and a factor
  within 0.0005 of 1 add no line to the row.
- A scan that lists a subtitle Bazarr downloaded raises the same toast the trigger raises, through
  `LibraryScanner::takeBazarrArrivals()`, because Bazarr 1.5 names only the video's folder when it
  calls, so the subtitle is first found by the scan its trigger runs.
- While a subtitle manager connection is unavailable, the Health item that names it says
  that New Subtitles gets no provider or score and that the requests below fail until it is available again.
- Deleting the connection deletes its rows, through `SubtitleDownloadDataPurge`. The connection
  has no Clear Data, because its rows are read once and nothing reads them again.

## The webhook

Bazarr keeps one webhook address, under Settings, General, External Integrations in 1.5.4 to 1.6.0
and under Settings, Application, General, Incoming Webhooks from 1.6.1, and saves it as
`general.use_external_webhook`, `general.external_webhook_url`, `general.external_webhook_username`,
and `general.external_webhook_password` in each of them. It sends Basic credentials only when both
the username and the password are saved, so Tabularr writes the username `token` and the trigger's
token as the password, and the token never travels in the URL.

- Setup's Automation step lists each Bazarr connection beside the media managers, and its Save
  writes the trigger "Bazarr: Library Scan" into the webhook, through `SetupTriggers`. A trigger
  the webhook already calls is kept with its task, rather than replaced by Setup's own.
- Settings → Triggers offers Set in Bazarr in the wizard of a Bazarr trigger, through
  `SubtitleManagerTriggerWebhook`.
- An address in the webhook that is not one of Tabularr's triggers is written over only after the
  person answers Replace in a question that names the address. A hook at Tabularr's own address of
  a trigger it no longer holds is written over without asking.
- Bazarr sends no test message to an address it has not saved, so Setup's Check leaves Bazarr out.
  Bazarr sends the token at its next subtitle event, so before Setup or Set in Bazarr writes the
  webhook, `AppReachCheck::reachFromHere()` posts a check code to the address's `/hooks/check` from
  Tabularr itself, and the webhook is written only when Tabularr's own hook received the code.
- Deleting a Bazarr trigger leaves Bazarr's webhook as it is, because a person may rely on that one
  address, and the delete's answer says when Bazarr still calls the deleted trigger and where to
  clear it, through `SubtitleManagerTriggerWebhook::linesAfterDelete()`.

## Requests the New Subtitles page sends

A subtitle file that waits on New Subtitles offers Delete and Blacklist and Ask Bazarr to Sync,
while a subtitle manager connection is turned on, when Bazarr's trigger listed it or a subtitle
manager's history holds it, as `SubtitleManagerOffer` says for the page, the strip of Edit
Subtitles, and the request alike. A subtitle someone uploaded in the subtitle manager came from no
provider, so a blacklist entry keeps nothing from being downloaded again, and it offers Ask Bazarr
to Sync while its Delete and Blacklist is off. While a subtitle manager connection is turned on,
every waiting row of the page shows Delete and Blacklist in the same place, and a row the request
does not apply to shows it `aria-disabled` with the reason `NewSubtitlePageRow::rejectOff()`
gives in its tooltip. `NewSubtitleRequests` writes one
row per subtitle into `runtime.media_subtitle_requests` and starts the system task Ask the
Subtitle Manager, `AskSubtitleManagerSystemTask`, so the page answers at once. The page and the row
it draws again name the connection from the database alone, through
`SubtitleDownloadReader::connectionOf()`, so a subtitle manager that answers late never holds the
page's request; only the run asks it which media managers it follows. The task hands the
rows to `SubtitleManagerRequestRunner`, which sends them one after another from the worker. The
page's line above the list says that Tabularr is asking, by the name of the connection the run
asks, and carries the request IDs in `data-subtitle-requests`. When the run ends, it publishes
`subtitle.requests.ended` with those IDs and what happened, and the line says that instead: the
request's own sentence for one request that did what it asked, nothing for one that did not,
whose toast already said why, and how many did what was asked for several.

| Column | What it holds |
|---|---|
| `action` | `reject` for Delete and Blacklist, `resync` for Ask Bazarr to Sync |
| `state` | `waiting`, `done`, or `failed` |
| `message` | The sentence of how the request ended, which the row shows for a done request and keeps in the tooltip of its alert for a failed one |
| `offset_ms`, `speed` | What a finished sync moved, as Basic Sync names it |
| `before_text`, `extension` | The subtitle before a sync, compressed, for the row's Compare |

- Both requests make the subtitle manager change the file, so `SubtitleManagerRequestAccess` turns
  them off while Library Access is Read Only, for every library or for the subtitle's own, and the
  runner fails one asked before that changed. A library Tabularr cannot write does not stop them,
  because the subtitle manager writes the file, often as another user.
- A reject is done once the file is gone, because Bazarr deletes it, and the file's row is then
  marked gone from disk, which takes it off the page. Bazarr refuses a subtitle it has not indexed
  yet, so a refusal is asked once more after `SUBTITLE_REJECTION_RETRY_SECONDS`. `BazarrApi` says
  what Bazarr answered in plain words, with its known sentences rewritten and any other words
  quoted, and keeps the address and the HTTP status in the failure's cause, which the log line
  appends. Bazarr 1.5 can
  save the next subtitle it finds at the same name inside the request, so the runner takes a
  `FileStamp` of the file before it asks and treats a file of another size, time, or file number
  at the name as Bazarr's work too. It then never asks again, because the newest download at that
  name in Bazarr's history is the new subtitle, which a second request would delete and blacklist,
  and it leaves the row to follow the new subtitle, which the hook or the next scan records.
  The runner reads that stamp with `FileStamp::ofOpened()`, and asks whether the file is still
  there by opening it, because the subtitle manager deletes the file from another computer, often
  over a network mount, whose `stat()` can answer from its attribute cache with the file it had.
  On an NFS mount on Debian 13 a `stat()` right after Bazarr deleted the file still found it, and
  the page said Bazarr did not delete it, while an open goes to the server.
- A resync keeps the subtitle as it is, asks Bazarr, and reads the progress every
  `SUBTITLE_RESYNC_POLL_SECONDS` for at most `SUBTITLE_RESYNC_WAIT_SECONDS`, from the history's sync
  row and the list of jobs. Bazarr calls no trigger after a sync, so the runner compares the file
  before and after with `SubtitleTimingComparison` and records the new version as Tabularr's own
  rewrites are, so the row keeps its state.
- Every request that ends calls `NewSubtitlesNotifier::changed()`, so each open page redraws the
  row. A canceled run ends every request it had not finished as failed.
- A request that ends as failed also calls `NewSubtitlesNotifier::requestFailed()`, which
  publishes `subtitle.request.failed` with the toast's sentence, and `app/subtitle-request-toast`
  raises one error toast for it on every open page, because the request can end a minute after the
  button was pressed. Each failure is a `SubtitleRequestSentence`: the row's sentence says "the
  subtitle", because the row shows which one it is, and the toast's names it as
  `SubtitleRequestName` words it, such as "the English subtitle file ending in .en.hi.srt of Copper
  Valley (2019), Season 2, Episode 3", so two failures at once are told apart. The end of the file
  name is what the row shows after the video's name, which `SubtitleRequestNames` reads from the
  other files of the subtitle's media item in its folder. A row Tabularr cannot read gives no name,
  and its toast says the row's sentence. A Read Only refusal keeps its own words after the name, so
  its toast keeps the button to the switch. A subtitle manager that was not reached or refused the API key is worded
  by `ConnectionFailure::sentence()`, as the Test button words it, because the failure's own
  message ends with the request the client sent, which the client's line on the Events page keeps. The row shows the sentence no longer as text: it shows the Danger alert
  Not blacklisted or Not synced, which `NewSubtitlePageRow::requestFailedLabel()` names, with
  the sentence as its tooltip.
- A failed request the subtitle manager declined is counted apart: its history no longer lists the
  subtitle, it answered with its own short sentence, which `BazarrApi` marks
  `SubtitleManagerRefusal::Declined` when the body is one JSON string and the status is 400 or
  more and no refused key, or its sync changed nothing. The row says why, so the run completes
  with a warning rather than failing, and Health stays quiet. No answer, a refused key, a crash's
  page, and what Tabularr itself refused are failures, and a run where no request ended as asked
  and one failed that way fails.
- A request is deleted when the next one is added once it is older than
  `SUBTITLE_MANAGER_REQUEST_KEEP_DAYS`.
