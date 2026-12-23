---
covers:
  - src/Realtime/Mercure
  - src/Realtime/RowMutation
  - src/Web/Views/layout.php
  - web/assets/js/app/mercure.js
  - web/assets/js/app/mercure-stream.js
  - web/assets/js/app/mercure-worker.js
  - web/assets/js/app/live-morph.js
  - web/assets/js/app/task-monitor.js
  - web/assets/js/app/task-stage-monitor.js
  - src/Web/Security/MercureSubscriberCookie.php
  - src/Config/Deployment/MercureHubIdentity.php
  - src/Config/Deployment/MercureModule.php
  - src/Config/Migration/MercureLegacyKeyMigration.php
  - bin/render-caddyfile.php
  - Caddyfile.template
  - deploy/linux/tabularr.service
  - tests/PHPStan/Rules/NoMercureEnvAccessRule.php
  - tests/PHPStan/Rules/NoMercureTopicLiteralRule.php
  - tests/PHPStan/Rules/NoMercureInlinePayloadRule.php
  - tests/PHPStan/Rules/NoDirectMercureTransportAccessRule.php
---

# Mercure + HTMX

The browser learns about work it did not start through Mercure, a push hub inside the
FrankenPHP server, and swaps server-rendered HTML through HTMX. Nothing polls while the hub
delivers. This document is the contract for every topic, event, and producer.

Three classes define the contract, and a live-update problem is traced through them rather
than by searching for strings.

| Class | Owns |
|---|---|
| `MercureTopics` | Every topic string |
| `MercureEvents` and `Events/*` | Every event-type string and the typed payload of each |
| `MercurePublisher` | Every publish, its presence gate, and its logging |

Four PHPStan rules hold the contract. `NoMercureTopicLiteralRule` refuses a topic literal
outside `MercureTopics`, `NoMercureInlinePayloadRule` refuses a payload built outside
`Events/`, `NoDirectMercureTransportAccessRule` lets only `MercurePublisher` inject
`MercureTransport`, and `NoMercureEnvAccessRule` lets only `MercureSettingsFactory` read
`MERCURE_*` variables. CODING_STANDARDS "Mercure (Real-Time Push)" states the coding rules.

The server's own processes reach the hub on its loopback port with a signed token. Another
account may listen on that port while the server restarts, so `MercureTransport` and
`MercurePresenceClient` each ask the system who holds every new loopback connection, through
`App\Core\Net\ServerPortCheck`, after the connect and before any byte of the request. A
connection whose server side or port is another program's is aborted, and the publish or
presence query fails with a warning that says so. A connection judged once is not asked about
again while cURL keeps it alive. SECURITY.md "The hub's port" has the rule.

Both keep one cURL handle per process, so a burst of events reuses one connection. The hub
closes a connection that stays idle, and the socket then waits in CLOSE-WAIT until this side
closes it too, which the worker of a Get Recent Changes from Managers and Servers run held twice for 25 minutes on
2026-11-27. `TaskWorkerService` therefore calls `MercurePublisher::closeConnection()` and
`CachedMercurePresence::closeConnection()` after each run it takes, and the next publish or
presence query opens a new connection. Each request on the reused handle sets
`CURLOPT_CA_CACHE_TIMEOUT` to `SystemCertificateStore::CA_CACHE_SECONDS`, because libcurl
otherwise keeps the trusted roots it read for the handle for 24 hours, so a hub at an https address
would see a root added to or removed from Windows only a day later. Each client also replaces its
handle with a new one once the handle is 60 seconds old, and before the first request after the
supervisor wrote the file of trusted roots again, which `SystemCertificateStore::trustedRootsStamp()`
tells from the file's size and times, because the reused handle keeps its connection to the hub and
resumes its TLS session, and neither is checked against the trusted roots again. A new handle makes
the full handshake, so a hub whose root was removed is refused within the supervisor's 60 seconds,
at the cost of one full handshake a minute. A hub at an http address gets a new handle on the same
schedule, which costs one new connection a minute.
PACKAGING.md has the measurements.

---

## 1. Topic Map

Topics are consumer-specific. Each stream goes to the topic only its consumer subscribes to,
so the app can ask the hub whether anyone is listening before it publishes.

| Topic | Builder | Consumer |
|---|---|---|
| `/tasks` | `MercureTopics::tasks()` | Every page, for the task summary life cycle |
| `/tasks/{jobId}` | `MercureTopics::task($id)` | The task monitor, for one job's progress |
| `/tasks/{jobId}/files` | `MercureTopics::taskFiles($id)` | The task monitor, for the status of each file, or of each season or title of a run that reports by them |
| `/media/rows` | `MercureTopics::mediaRows()` | The Media Table, for row mutations and row badges |
| `/mem` | `MercureTopics::mem()` | The memory readout |
| `/events` | `MercureTopics::events()` | The Events settings page |
| `/script-tasks` | `MercureTopics::scriptTasks()` | The Script Tasks settings page |
| `/library/stats` | `MercureTopics::libraryStats()` | The library stats panel |
| `/setup/webhooks` | `MercureTopics::setupWebhooks()` | Setup's Automation step and the Status page, which redraw each app's webhook result when its job ends |
| `/media/title-tags` | `MercureTopics::titleTags()` | The Media Table, for title tags |
| `/subtitles/embedded/{mediaFileId}` | `MercureTopics::embeddedText($id)` | The subtitle editor, waiting on one video |
| `/subtitles/speech/{mediaFileId}` | `MercureTopics::speechChecks($id)` | The Sync to Audio step of Edit Subtitles, waiting on a check of one video's subtitle against its audio |
| `/subtitles/waveform/{mediaFileId}` | `MercureTopics::waveforms($id)` | The Edit step of Edit Subtitles, waiting on the first read of one video's waveform |
| `/mediainfo/read` | `MercureTopics::mediaInfoRead()` | New Subtitles, while a row names its video by the file's name |
| `/notifications` | `MercureTopics::notifications()` | The Notifications settings page |

Every subscription names an exact topic. The Mercure 1 hub drops an update for a subscriber
that names a URI template, so a topic never holds `{` or `}`, and `MercureTopicsTest` fails on
one. The braces in the table stand for an integer.

A per-file task status never goes to `/tasks`. The task monitor gets it on
`/tasks/{jobId}/files`, and an open Media Table gets it as an optional badge on
`/media/rows`.

---

## 2. Shared PHP and JS Contract

`layout.php` writes `window.mediaUiBootstrap.mercure` from the PHP constants: `events` from
`MercureEvents`, `topics` from `MercureTopics` for the topics a script names itself, and
`workerUrl` for the shared worker. `mercure.js` and every other consumer read event names from
there, so renaming an event changes one constant.

| Side | Source | File |
|---|---|---|
| PHP event types | `MercureEvents::TASK_PROGRESS` and the rest | `src/Realtime/Mercure/MercureEvents.php` |
| PHP topics | `MercureTopics::tasks()` and the rest | `src/Realtime/Mercure/MercureTopics.php` |
| PHP payloads | `TaskProgressEvent::make()` and the rest | `src/Realtime/Mercure/Events/*.php` |
| JS event types and topics | `mediaUiBootstrap.mercure` | `src/Web/Views/layout.php` |

A page's own topics arrive as `window.mediaUiBootstrap.mercureUrl`, built by
`MercureSettings::subscribeUrl()` in the page's controller. The task monitor's arrive on its
partial.

---

## 3. Event Catalog

Every event carries `version` and `timestamp`, except `mem.summary`, which carries neither, and
`setup.webhooks.updated`, which carries no `timestamp`.

| Event | Topics | Payload beyond `version`, `event_type`, and `timestamp` | Producer |
|---|---|---|---|
| `task.progress` | `/tasks`, `/tasks/{jobId}` | `task_job_id`, `status`, `percent`, `message`, `current_file`, `task_key`, `task_label`, optional `task_icon`, optional `media_file_id`, optional `current_media_file_id` for the file in flight, on a run's last update `desktop_notice`, whether the desktop window raises a notification for it (`DesktopNotice`), `start_moved` on the event of a queued run whose start moved later, `result_counts` on the event of a run that holds a count, and the caller's `extra` keys | `TaskProgressReporter`, `BatchProgressBridge`, `TaskWorkerService`, `MercurePublisher::publishJobQueued()` and `publishJobStartMoved()`, and `ClosingRunUpdate` for a run the reaper ended, which the reaper and `RunWorkerPulseDuty` call |
| `task.worker` | `/tasks` | `task_job_id`, `worker` of `working`, `silent`, `stopped`, or `gone`, and `quiet_seconds` since the run last wrote anything | `RunWorkerPulseDuty` through `MercurePublisher::publishTaskWorker()`, every `RUN_WORKER_PULSE_SECONDS` for each running job. The Task Dashboard's card note reads it, so it needs no polling |
| `task.jobs.mutated` | `/tasks` | `action` of `status_set`, `deleted`, or `reviewed`, `job_count`, and `status` or `reviewed` for those actions | `MercurePublisher::publishJobsMutated()` from the bulk task actions and retry |
| `task.file.updated` | `/tasks/{jobId}/files`, `/media/rows` | `task_job_id`, `media_file_id`, `status`, `lane`, `reason` | `MercurePublisher::publishFileUpdated()` |
| `task.files.discovered` | `/tasks/{jobId}/files` | `task_job_id`, `media_file_ids` | `MercurePublisher::publishFilesDiscovered()` |
| `task.unit.updated` | `/tasks/{jobId}/files` | `task_job_id`, `unit_id`, `state` | `MercurePublisher::publishUnitUpdated()` |
| `file.scanning` | `/media/rows` | `media_file_id`, `task_job_id` | `MercureRowUpdatePublisher::publishFileScanning()` |
| `file.status` | `/media/rows`, and `/tasks/{jobId}/files` for a task | `status`, `lane`, `file_ids`, and `task_job_id` with `reasons` by file ID for a task, or `scan_job_id` with one `reason` for a scan | `MercureRowUpdatePublisher::flush()`, `MercurePublisher::publishFileStatusBatch()` |
| `row.mutation` | `/media/rows` | `action`, `media_file_id`, `media_file_ids`, `old_media_file_id`, `scan_job_id` | `MercureRowUpdatePublisher`, and `TaskRowMutationDispatcher` through `MercurePublisher` |
| `mem.summary` | `/mem` | `current_mb` | `WebKernel` after a request that moves memory by 1 MB or more |
| `events.flushed` | `/events` | Up to 20 new event rows | `MercureFlushedEventsAnnouncer` |
| `script_tasks.updated` | `/script-tasks` | Nothing, because the page reads its list again | `ScriptTaskChangeNotifier`, from `ScriptTaskSwitch`, `ScriptTaskProbeRun`, and `ScriptTaskLoader` after a write that moved a row |
| `library.stats.ready` | `/library/stats` | The library ID | `UpdateLibraryStatisticsSystemTask`. A stale panel's watcher reads the panel again, and so does the loader of a panel rendered from fresh statistics, because statistics computed during a scan are fresh and the scan computes them again at its end |
| `title.tags.changed` | `/media/title-tags` | The catalog, or the title IDs that changed | The title tag controllers, the API, `MetadataChoicesController`, `EpisodeOrderChoices`, `TitleActionController`, `SyncTitleTagsSystemTask`, and `RebuildTitleMetadataSystemTask` |
| `staged.outputs.changed` | `/tasks` | `count`, the count of staged outputs, and `ids`, the staged rows the change is about, when the sender knows them | `StagedOutputNotifier`. mercure.js raises `staged-outputs-changed` for the first message at once and then at most once a second, with the last message when they stop, because a run that stages several files a second sends one for each and the Staged Files page and the top bar read their lists on each event. While the person turns the wheel, scrolls, or types, it waits until half a second after the last of those before it raises the message, so a read never lands between two steps of a scroll or two letters. The event names the rows of every message it passes on, so the Staged Files page reads only those rows, as "Lists the server draws" in LIVE_ROW_UPDATES.md says, unless a message named none or the tab was hidden. A hidden tab raises nothing until it is shown, and then raises the last message at once |
| `subtitles.new.changed` | `/tasks` | The count of subtitles waiting on New Subtitles, in `checked` the rows a person marked as checked, and in `ignored` the rows a person ignored, which a New Subtitles page draws in their place | `NewSubtitlesNotifier`, from `SubtitleChecks` after every change but a scan's, because the top bar link also follows `scan-state-changed` |
| `subtitle.arrived` | `/tasks` | The toast of a subtitle Bazarr downloaded that waits on New Subtitles: an ID of its own, the sentence, the address that opens the subtitle, and the page's | `NewSubtitlesNotifier::bazarrDownloaded()`, from the Bazarr hook and from the run a Bazarr call starts, which `app/subtitle-arrival-toast` gathers for 2.5 seconds into one toast |
| `subtitles.downloads.read` | `/tasks` | `rows`, the New Subtitles rows whose subtitle has a stored read of the subtitle manager's history now, or the rows a page asked for in a pass that no subtitle manager answered | `NewSubtitlesNotifier::downloadsRead()`, from `SubtitleDownloadDuty` after a pass that stored a read, or after a pass that stored none, when its rows say when Tabularr asks again. mercure.js raises `subtitle-downloads-read`, and `app/new-subtitles` asks for the rows of the event that the page shows again |
| `subtitles.new.read` | `/tasks` | `rows`, the New Subtitles rows whose alerts were read and kept, and `checked`, true when they are every row of videos whose check against the speech ended | `NewSubtitlesNotifier::subtitlesRead()`, from `ReadNewSubtitlesSystemTask` after each batch and from `SpeechCheckFollowUp` after checks end. mercure.js raises `new-subtitles-read`, and `app/new-subtitles` asks again for the rows of the event that the page shows and has not read itself, as it does for `subtitle-downloads-read`, or for every row it names when `checked` is true |
| `subtitle.requests.ended` | `/tasks` | The end of a run of Ask the Subtitle Manager: an ID of its own, the IDs of the requests it sent, the sentence that says what happened, which is empty when the run's one request failed and its toast said why, and whether every request did what it asked | `NewSubtitlesNotifier::requestsEnded()`, from `SubtitleManagerRequestRunner::run()`. mercure.js raises `subtitle-requests-ended`, and `app/new-subtitles` writes the sentence into the line above the list that waits for those request IDs, in the success or the error tone, or empties the line when the sentence is empty |
| `subtitle.request.failed` | `/tasks` | The toast of a request to the subtitle manager that did not end as asked: an ID of its own and the sentence that names the subtitle and says why | `NewSubtitlesNotifier::requestFailed()`, from `SubtitleManagerRequestRunner` when a Delete and Blacklist or an Ask Bazarr to Sync ends as failed. mercure.js raises `subtitle-request-failed`, and `app/subtitle-request-toast` raises one error toast for each ID |
| `connections.changed` | `/tasks` | Nothing, because each page that says what a piece of work needs reads it again | `LibrariesAndConnectionsSave::saveConnections()`, after every save of the connections, from Settings, Setup, or a restore. mercure.js raises `connections-changed`, which the schedules lists follow, so a row that waited for a media manager or a media server shows its next run |
| `health.changed` | `/tasks` | Nothing, because the Health list and the top bar's badge each ask for themselves again | `AwaitedOutages`, after a check of the connection monitor that found a connection unavailable or available again, or that took a run out of the failed tasks Health counts |
| `topbar.pages.changed` | `/tasks` | Nothing, because each page fetches its top bar again | `TopbarPagesNotifier`, from the save of a feature's switch or a wrong episode guard switch on a Settings page or on Setup's Features step. mercure.js raises `topbar-pages-changed`, which the bar's alerts and Metadata Matches' view switch follow, and the save's own answer names that event in `HX-Trigger`, so the tab that saved follows without the hub |
| `provider.matches.changed` | `/tasks` | `title_ids`, the titles the decision took off the view they were on, and `redraw`, true when a run of Set Episode Order in Media Servers names the series it set, which may still belong to their view, and `applying`, true while that run reads a series again because the server is still applying the order, and `server_reads`, true when media servers were read again after files of these series were renamed, and `run_id`, the run a card or one of its dialogs started on the series, 0 for none, and nothing else, because each page fetches the counts it shows again | `ProviderMatchesNotifier`, from each decision on Metadata Matches, in the Metadata Matches dialog, or on the Order tab, and from the save of a required provider, and `SetEpisodeOrderSystemTask`, with `redraw`, after a run that set an order, so a view that shows one of its series is drawn again in place. With `applying`, the tab that started the run draws the card too, so it says Updating while the run reads. `RenamedSeriesEnds`, with `redraw` and `server_reads`, after each settled read of renamed files, which draws only the cards that say Updating for it. `SeriesRuns::announce()`, with `redraw` and `run_id`, when a run is started on a series, which draws only the cards that do not name that run yet. mercure.js raises `provider-matches-changed` with the titles in its `detail`, which the top bar's alerts, the overview's cards, and the Matches list and view counts of Metadata Matches follow, and a view of Metadata Matches takes away the card of each title named, except the card whose own decision still waits for its answer. The decision's own answer names that event in `HX-Trigger`, so the tab that decided follows without the hub |
| `embedded.text.extracted` | `/subtitles/embedded/{mediaFileId}` | `media_file_id`, `cache_key`, `state` of `ready` or `failed`, `reason` | `EmbeddedTextExtractionRunner` |
| `subtitles.speech.checked` | `/subtitles/speech/{mediaFileId}` | `media_file_id` | `SpeechCheckFollowUp`, after checks of the video's subtitles against its audio ended |
| `subtitles.speech.read.progress` | `/subtitles/speech/{mediaFileId}` | `media_file_id`, `read_minutes`, the whole minutes of the track read, and `total_minutes`, the minutes it plays, or null when the container does not say | `ReadSpeechProfilesSystemTask` while FFmpeg reads the video's audio, the first at once and then when a whole minute more is read and `SPEECH_PROFILE_READ_PROGRESS_SECONDS` passed |
| `subtitles.waveform.read.progress` | `/subtitles/waveform/{mediaFileId}` | `media_file_id`, `audio_stream`, the audio track read, `read_minutes`, the whole minutes of the track read, and `total_minutes`, the minutes it plays, or null when the container does not say | `WaveformReadJob` in the `waveform-read` process while FFmpeg reads the track, the first at once and then when a whole minute more is read and `Waveforms::PROGRESS_SECONDS` passed |
| `subtitles.waveform.read.ended` | `/subtitles/waveform/{mediaFileId}` | `media_file_id`, `audio_stream`, and `read`, true when the waveform is kept and false when the read failed | `WaveformReadJob` when a read ends, and `SubtitleWaveformController` when the read process could not start. A read that every page stopped waiting for publishes nothing, because no page waits |
| `mediainfo.read` | `/mediainfo/read` | `media_file_ids`, the files whose MediaInfo one write stored | `MediaInfoService`, after each write of a scan's or a task's reads and after a detailed read, through `MercurePublisher::publishMediaInfoRead()`, which fails closed, so nothing is sent while no page listens |
| `notification.delivered` | `/notifications` | `target_id`, `delivery_id`, `event_id`, `event_kind`, `state` of `delivered`, `failed`, or `pending`, `status`, `error`, `duration_ms` | `NotificationSender` through `MercurePublisher::publishNotificationDelivered()` |
| `setup.webhooks.updated` | `/setup/webhooks` | `kind`, the kind of Setup run whose app job ended, and no `timestamp`, because the page draws the result again from the run's record | `SetupWebhookJobRunner`, when each app's job that writes a webhook Setup adds ends. mercure.js raises `setup-webhooks-updated`, which Setup's Automation step and the Status page's Health section follow |

### `task.progress`

On the task dashboard it updates `#td-active-job-{id}` and `#td-history-job-{id}` in place.
The Active Now region is fetched again only when a life-cycle change adds or removes a card, when
any event comes for a run whose hidden card waits for its start time or for a working run that goes
back to the queue, and at the moment the region names in `data-task-next-change-ms`.

A queued run that waits for its start time shows nowhere that shows what runs now, as TASK_ENGINE.md
"A run that waits for its start time" says, and a run whose time comes while a concurrency limit
holds it sends no event. So the top bar's task count, the sidebar's Task Activity, and the scan
button carry `data-next-start-ms`, the time until the first such run starts, and
`app/task-activity-refresh` fires their `run-start-time-came` trigger then. The task chips read their
`next_start_ms` the same way. A `queued` event, which a run brought forward or a run that goes back
to the queue sends, makes the top bar's count, the sidebar, the chips, and the scan buttons read
themselves again, a second `queued` event of the same run included, because only the server can tell
whether that run now waits for a start time and when it starts.

On every page, a run's own `failed` or `completed_with_errors`, one without a
`media_file_id`, raises `health-may-have-changed` on the body, and `#topbar-health` fetches
`/partials/topbar-health` again, so the failed-task warning appears while the page is open.

`TaskProgressEvent::toArray()` merges the `extra` bag into the payload, so PHP's
`extra['stages']` arrives in JS as `payload.stages`. Reading `payload.extra.stages` finds
nothing.

### The `stages` key

A task that declares stages through `TaskProgressReporter::setStageSnapshotProvider()` adds
`stages`, holding `{stages: [{key, label, state, done, total, note, elapsed_ms, figure}], tail}`,
where `state` is `pending`, `active`, `done`, or `skipped`. `figure` is the count of a stage
with no total of its own, drawn in the counter cell. A finished stage keeps what it did there,
as in `71 titles, 3,707 files`, and a media server that walks one library shows that walk's
count, as in `149,000 of 296,000 tracks`, while its note keeps the pass and the library's name.
The row draws the note on a line of its own under the stage's name, the state as a word in a
column of its own, and no count for a `pending` stage.
`task-stage-monitor.js` patches its rows from it by key. A row the list does not have yet is
added after the row the payload puts before it, which is how a scan's Changed Folders row appears
once the scan starts to walk the folders that changed during it. A row the payload no longer
names is removed, which is how a step the scan drops from its plan once it has walked the files,
such as Radarr when the scope holds no movie folder, leaves the list. No row is moved.

- It rides the existing emit, which is coalesced to one write and publish per
  `TASK_PROGRESS_EMIT_INTERVAL_SECONDS`. A checklist observes the work and costs it nothing
  measurable.
- The provider is a callable invoked after `emit()`'s coalescing return. `emit()` runs once
  per file on a scan, so building the payload before that return builds hundreds a second.
- The same JSON goes to `jobs.progress_stages_json` in the same UPDATE. The monitor therefore
  renders correctly when opened mid-run, and `TaskJobActionResolver` offers the staged
  monitor when that column is not empty.

### `task.jobs.mutated`

The job list changed out of band, through a bulk status change, a bulk delete, or a change to
the reviewed mark. It counts runs and never names them, because one action can change tens of
thousands and every consumer fetches the list again anyway. It is its own event type because
every dashboard consumer keys off a real `task_job_id`. `action` is a closed vocabulary apart
from job status, so `deleted` cannot be read as a status.

The handler reloads `#td-history-results` and `#td-active-results`. The acting tab also
refreshes itself directly, so the list updates with the hub down. It raises
`health-may-have-changed` too, because a review takes a run out of the top bar's warning.

### `row.mutation`

The one delivery path for a durable row change, from a scan or a task.
[LIVE_ROW_UPDATES.md](LIVE_ROW_UPDATES.md) covers the actions, the producers, and the browser
handling.

### `embedded.text.extracted`

A page that got `state: pending` from `GET /ui/subtitles/cues` or
`GET /partials/subtitles/preview` reads the track again when this arrives.
`app/subtitle-preview` subscribes while a pending column is on screen.
`app/track-editor-issues` refreshes its diagnosis only when the file ID and the current
`cache_key` both match, and unsubscribes when its modal closes.

### `subtitles.speech.read.progress`

A Sync to Audio step whose check waits carries `data-pending-event="SPEECH_CHECKED"`, and
`app/subtitle-diff` subscribes to the video's topic for both events while it waits. A progress
event for that video writes "It has read 12 of the video's 43 minutes.", or "It has read 12
minutes of the video." with no total, into the waiting state's `[data-speech-read-progress]` and
draws nothing else, and `subtitles.speech.checked` draws the step again. Each is published through `publishEvent()`, ungated, because a read
publishes at most once every few seconds and a publish nobody subscribes to costs the hub nothing.

### `mediainfo.read`

A New Subtitles row whose Video cell names a movie's video by its file name, because nothing gave the
video a quality or a resolution yet, carries `data-label-video` and `data-label-wait`.
`app/new-subtitles` subscribes while such a row is on the page, asks for the row again when the event
names its video, so the cell shows the resolution MediaInfo measured, and unsubscribes once no row
waits.

### `notification.delivered`

The sender publishes one for every attempt it records, a retry included, and never names the
target's address. `app/mercure` dispatches it as `notification-delivered-event`.
`app/settings-notifications` reloads the target list once a burst settles, reloads an open
Deliveries dialog for the same target, and hands the event to
`app/notification-target-dialog`, which shows a Send Test result when `event_id` matches the
test it sent.

---

## 4. Producer and Subscriber Matrix

### 4a. Who publishes what where

| `MercurePublisher` method | Events | Topics, presence class, and policy |
|---|---|---|
| `publish()` | Any | The caller's topic, ungated |
| `publishEvent()` | Any typed event | The caller's topic, ungated |
| `publishJobQueued()` | `task.progress` | `/tasks`, Browser, fail-open |
| `publishJobsMutated()` | `task.jobs.mutated` | `/tasks`, Browser, fail-open |
| `publishTaskWorker()` | `task.worker` | `/tasks`, Browser, fail-open |
| `publishTaskEvent()` | Any | `/tasks/{jobId}`, JobMonitor, and `/tasks`, Browser, both fail-open |
| `publishFileUpdated()` | `task.file.updated` | `/tasks/{jobId}/files`, JobMonitor, fail-open, and `/media/rows`, Browser, fail-closed |
| `publishFileStatusBatch()` | `file.status` | The same two as `publishFileUpdated()` |
| `publishFilesDiscovered()` | `task.files.discovered` | `/tasks/{jobId}/files`, JobMonitor, fail-open |
| `publishUnitUpdated()` | `task.unit.updated` | `/tasks/{jobId}/files`, JobMonitor, fail-open |
| `publishRowMutation()`, `publishFileMutated()`, `publishFileInserted()`, `publishFileRemoved()`, `publishAddRemove()`, `publishAddRemoveMany()` | `row.mutation` | `/media/rows`, Browser, fail-open |
| `publishRowBadge()` | `file.scanning`, `file.status` | `/media/rows`, Browser, fail-closed |
| `publishNotificationDelivered()` | `notification.delivered` | `/notifications`, ungated, because the sender lives for one run and a gate would probe the hub as often as it publishes |

A payload two topics share travels on one update naming both. The hub delivers an update to a
subscriber once however many of its topics that subscriber holds, and a task monitor holds
`/tasks/{jobId}` and `/tasks` at once. One update per topic would reach such a page twice, and
because every tab shares one connection, a monitor open anywhere would double the updates
everywhere. `MercurePublisher::gatedPublish()` gates each topic on its own and names only the
topics that pass.

### 4b. Who subscribes to what

| Page | Topics | Built in |
|---|---|---|
| Every other page | `/tasks`, `/mem` | Its controller, or `WebKernel` for the error pages |
| Media Table and media detail pages | `/tasks`, `/mem`, `/library/stats`, `/media/rows`, `/media/title-tags` | `MediaTableController` |
| Events settings | `/tasks`, `/mem`, `/events` | `SettingsEventsController` |
| Script Tasks settings | `/tasks`, `/mem`, `/script-tasks` | `ScriptTaskController` |
| Notifications settings | `/tasks`, `/mem`, `/notifications` | `NotificationController` |
| Task monitor | `/tasks/{id}`, `/tasks/{id}/files`, `/tasks`, `/mem` | `TaskPartialsController` |

---

## 5. Task Monitor

The task monitor pulls the truth and treats every pushed event as a hint.

- `runtime.job_files` is the one source of a file's state in a run. The monitor's table, its
  counts, and its progress band all render from it.
- The worker persists a status before it publishes the event, so a pull after an event
  always shows that status.
- Every event names its file by `media_file_id` and carries the new status. Applying it twice
  equals applying it once, and missing it is repaired by the next pull.
- `GET /partials/task-monitor/{id}/files` renders the full current state with no dependence on
  earlier events.
- The browser keeps no state the pull cannot reproduce.

`task-monitor.js` names the job's topics on open and withdraws them on close, because a topic
left behind keeps a finished job publishing to nobody. It answers `task.file.updated`,
`file.status`, and `task.files.discovered` with one coalesced pull, so the server decides row
order and filtering. A run that reports by season or title answers `task.unit.updated` instead,
which comes when a unit's first file starts and when its last file ends, and passes over the
events of single files, so a long season or title asks for no pull while its files go by. Every pull patches the page in hand in place, whether or not the list
follows the run: a row, a failure cause, or a count the pull did not change keeps its node, so
a reader's text selection, an opened fold, and a retry's Open Task button survive it.
`app/dom-morph` does the patch, and HTMX swaps nothing. A live pull waits while a row's Files menu is open, and while the reader
has text selected in the list or the failures box, and runs once they are done. A `file.status` counts only when its `task_job_id` matches, because a
scan's `file.status` on the same connection names its run as `scan_job_id`. The hub replays nothing, so the
monitor pulls again once a reconnect opens, at most once per coalescing window. While
`isMercureLive()` is false and the run is not finished, it pulls every 5 s, the same gate
`installScanFallbackPoll()` uses for a scan on the Media Table. That pull adds `stages=1`, so the
partial sends the Stages card too, because the card's line otherwise moves only with the `stages`
key of a progress event that never arrives.

Following the run stops by itself when the run finishes more than four files a second over at
least 3 s, measured from the done counts of the pulls in the last 10 s, because a list that
moves faster cannot be read and only jumps. The note *Too fast to follow* says so, and a person
who follows again keeps following, because they chose it. Choosing Following Live while it
follows turns it off.

A missing row is a bug in the write path, a disposition that does not update
`runtime.job_files`, and is fixed there. A client retry loop hides it.

---

## 6. Architecture

- `app/mercure-worker` holds the browser's one Mercure connection, and every consumer
  registers a listener on `app/mercure-stream` rather than opening an `EventSource`. The app
  is served over plain HTTP, so a browser speaks HTTP/1.1 and allows six sockets per origin,
  and an SSE stream never ends. Three streams per tab reach that ceiling at two tabs, and
  every later request to the origin then waits.
- The worker is a SharedWorker named `media-ui-mercure`, one instance per origin. Each tab
  attaches over a MessagePort, names its topics and event names, and pings every 15 s. The
  worker subscribes over the union of every tab's topics, repeats each frame to every port,
  reports whether the socket is open and drops a port silent for 150 s.
- A tab leaving says `bye`, and the worker drops its port at once and closes the socket when
  no port is left. `detachMercureStream()` says the same for a page that stays, which the
  desktop window does when the tray stops or restarts the Server, so an open window does not
  hold the Server's shutdown to Caddy's grace period. The reload that follows attaches again.
- The 150 s margin covers timer throttling, because a browser runs a hidden page's timers at
  most once a minute. A dropped port that speaks again gets `rehello` and registers again,
  because a frozen page is thawed rather than reloaded.
- A page in WebView2, the desktop window's engine on Windows and the one engine with
  `window.chrome.webview`, opens a dedicated Worker from the start. WebView2 connects every page
  after the first to the instance that ended with the page before it, which answers nothing, so
  every page load in that window waited 3.2 s before it held a connection of its own, and it is
  live in about 0.17 s now.
- A SharedWorker that does not answer `hello` within 3 s is replaced by a dedicated Worker
  for that tab. So is
  one that answers and is not connected 3 s after the page itself has reached the server, and
  a page that cannot reach the server asks again every 3 s while it is not live, because a
  worker with no network never reconnects by itself. A browser with a dedicated Worker but no
  SharedWorker runs one connection per tab and warns in the console.
- A socket still connecting 250 ms after the worker opened it makes the worker fetch the head
  of its own script, and a fetch that fails sends every tab `nonet`. A tab whose own fetch of
  the same file succeeds then holds a dedicated Worker at once. The browser pane of Claude's
  desktop app gives a SharedWorker on a plain-HTTP LAN address no network: a fetch inside it
  fails in a millisecond while its socket neither opens nor fails, and every page load there
  waited 6.3 s for the checks above before this. It is live in about 0.6 s now.
- The worker reports a tab live once a socket is open that carries every topic the tab asked
  for, so a tab that joins an open socket without its topics turns live only when the socket
  reopened with them opens. A tab whose topics the old socket carried stays live across that
  reopening, because the new socket resumes from the last frame, and every tab turns live
  again when there was no frame yet to resume from. Each page sets the performance mark
  `tabularr-live-updates-open` each time it turns live, which is how a page load's wait is
  timed in any browser.
- A Web Lock election cannot replace the worker. Web Locks exists only in a secure context,
  `https://` or `localhost`, so on a plain-HTTP LAN address every tab would hold its own
  socket.
- The union of topics keeps presence gating honest. A per-job topic enters the URL when a
  monitor opens and leaves when it closes, so an unwatched job still has no subscriber.
- `initMercureHook()` in `mercure.js` registers the page's listeners. It forwards
  `task.progress` as the `task-progress-event` CustomEvent on `window`, which the HTMX
  handlers and other modules listen for. A scan-family job's new status dispatches
  `scan-state-changed` on `document.body`, whose `detail.finished` is true for the status a run
  ends with. Check Files on Disk drops its kept answers on it.
- `isMercureLive()` and `onMercureOpen()` gate a fallback. A consumer checks the first on
  every tick and rereads its own state on the second, because the hub replays nothing sent
  while the tab was away. Each turn to live raises `live-updates-opened` on the body, the
  first one included, and every region an event of `app/mercure` refreshes names
  `live-updates-opened from:body` in its `hx-trigger`, so it reads its state again too. A module
  that listens for such an event reads its state again on `live-updates-opened` or through
  `onMercureOpen()`, and so does a module whose function `app/mercure` calls when an update
  arrives. `tests/js/live-updates-reread-guard.test.js` holds all three, with the few modules
  that keep no state, such as a toast, listed with their reason. The media table reads the
  rows on screen again through `app/row-mutation`, so a rename that ended while the tab was
  away shows the files' new names, the lanes of a run that ended then settle through
  `app/row-status`, and the folder totals ask each followed run again through
  `app/folder-task-totals`. A page's first block of rows comes in its own HTML, which the
  server read before the page's live updates opened, so when they open before the grid is
  built, the grid reads its rows again once it is built. A configured hub that is unreachable
  still reads as configured, so configuration answers neither question.
- The worker reports the socket closed on every error of the socket it holds, also while the
  browser reconnects that socket on its own, as it does after a restart of the hub. The open
  that follows is then a change every tab hears, so each `onMercureOpen()` listener rereads
  what it missed. A page whose drawn state waits on a frame that can come before its stream
  first opens, such as Settings → Script Tasks with a check still running, registers its
  listener when it starts, so the first open rereads it as well.

A region that a task's events or an action refresh carries `data-live-morph`, and `app/live-morph` patches
every HTMX swap into it with `app/dom-morph` rather than replacing it, because the page stays where
the person left it (CODING_STANDARDS "The page stays where the person left it"), and
`PageStaysInPlaceTest` fails on a region whose `hx-trigger` names a refresh without it. A refresh then changes
only the nodes whose markup changed, so a row's hover, an open row menu, a menu button's open
state in its `aria-expanded`, and a built combobox survive a task's start, end, and progress ticks. The Schedules and System Schedules lists, the
sidebar Task Activity, the topbar's task count and its alerts, the Tasks page's Active Now
and history regions, the Staged Files page, the Title Tags page's nav and pane, the library statistics panel, the
Libraries page's list and notices, Setup's webhook results, the Status page's Health section, the
Title Tags page's app cards, each card of Metadata Matches' Episode Matching, and the settings
lists an action draws again, such as Notifications, Triggers, Trash, and the Events history, opt
in, and a new region that live events or an action refresh opts in too. An answer to a control inside
the region whose `hx-swap` is `none`, such as the Trash list's Restore button, which only queues a job,
is not the region's, so it is left to HTMX, which swaps nothing, and the region keeps its rows. The region's `hx-select`
and `hx-select-oob` apply as HTMX would apply them, and each `hx-swap-oob` part of the answer,
such as the top bar's health badge or a page's header line, is patched into the element of its ID
the same way: `true` and `outerHTML` patch the element and `innerHTML` its children. An error, a
refused swap, and an out-of-band part with no element or with another swap style are left to HTMX.
An element that sends a request is never patched into one that sends none, such as Run for Real into
Edit Options in a dry run's Task Monitor. HTMX reads a patched element again only when its new markup
has a request, so the click it bound before would still send the old one, without its question.
A combobox whose container carries `data-combo-sent` keeps itself when only its value changed, so its focus,
its open menu, and a typed search stay. The attribute holds the value the request sent for the list, and the
answer's value is taken only while the list still holds it, so a choice made meanwhile is kept. A box that
scrolls and carries `data-holds-place` keeps the row that holds the focus at its place on the screen, or the
first row in view, also when a row above it grows. Reorder Files uses both.
A patch that takes the control holding the focus gives the focus to its nearest neighbor in its
list, as `app/focus-place` finds it. Rows without an ID of their own pair by `data-morph-key`, so a
row that leaves takes no other row's place, and a patch can name rows to `keep`, which stay exactly
as the person left them. Metadata Matches patches its page box that way after a Hide or an
Unhide (`app/review-matches-refill`): each title row and card that stays keeps its open Details,
the rows below move up, and the focus moves to the same button of the next row.

A server that knows which rows of a long list changed draws only those, and answers each other row
with a stand-in: an empty element with the row's ID and `data-morph-same`, which `app/dom-morph`
pairs with the live row and keeps as it is, inside and attributes, in the place the answer gives it.
The attribute names the classes the server decides by the row's place or by other runs, such as the
first row's and a row being accepted, and the stand-in's own classes say which of them the row has,
so the patch changes only those and leaves the classes a script gave the row. The page sends the
IDs of the rows it holds with such a read, so the server stands in only for those. A stand-in for a
row the page does not hold puts nothing in, and `app/live-morph` then raises `live-morph-incomplete`
on the region, which names it in its `hx-trigger` and reads all of itself again. Staged Files reads
this way for the rows a message named, as [LIVE_ROW_UPDATES.md](LIVE_ROW_UPDATES.md#lists-the-server-draws) says.

A patch pairs elements by ID and pairs the rest by position, so each item of a list in such a
region carries an ID of its own, such as `sidebar-task-<job>` and `sched-row-<schedule>`.
Without one, an item that ends hands its node to the next, and a bar slides from one task's
percent to another's. An element a script builds, such as a row's kebab, keeps its inside while
its own attributes are unchanged, so everything its build reads is in those attributes. An
element marked `data-script-filled`, whose inside a fetch of its own fills, such as a staged
row's Changes panel, is kept the same way, so it records that it was filled in a class, which a
patch neither compares nor writes. A state the reader gives an element that the markup also
renders, such as a staged row's open panel, which the markup renders `hidden`, is written over by
the patch, so the page's script keeps that state and draws it again in its `htmx:afterSwap`
listener, which still runs after a patch. A
kebab's name is in its configuration, or in its container's `data-menu-name`, for that reason, so a
rename builds the kebab again with its new label. A region's error answer keeps the
attributes that refresh it, because a patch copies them onto the live region.

A patch has HTMX read the region's new inside, never the region itself. HTMX reads an element
again when any attribute changed, and the classes it puts on a request's element during the swap
count, so reading the region forgets its request in flight and every request `hx-sync` queued
behind it. `app/dom-morph` lists in `changed` each element it inserted, put in place whole, or
gave other attributes, and a patch of the region's inside has HTMX read only those, outermost
first, because reading all of a 500-row list, as `processInside()` does, costs a read of Staged
Files more than the patch itself. A script that reads a list again after its own swap uses
`processInside()`.

HTMX puts its request class on the element that sends a request, which for a region that reads
itself is the whole region. A rule that reads that class names what it styles in its last part,
because a last part of a bare `*`, or the class inside a `:where()` or `:is()` of the last part,
makes Chrome restyle every element below the region twice in each read, which on Staged Files is
25,000 elements. `tests/js/css-request-class-rules.test.js` holds every stylesheet to that. A row
that a patch inserts at the top of such a list restyles every row after it when a rule reads a
row's neighbor, such as `.sf-list-head + .sf-item`, which cost Chrome about 100 ms for each row
inserted into 500, so the view marks the first row under each heading with a class of its own,
`sf-item--lead` on Staged Files, and the rule reads that class. A region whose refresh and changes must not cross carries `hx-sync`,
and its changes go out from it: the schedule lists queue their refresh, Refresh, the row
actions, and the dialog's save with `queue all`, so a refresh read before a change never
lands after the change's answer.

A request that waits in such a queue shows nothing, and HTMX reads a form only when its
request leaves the queue. `app/settings-schedules` therefore drops a second press of Save
while the first save waits, and withdraws a waiting save whose dialog closed. It asks for no
second refresh while one it asked for still waits, because that refresh reads the list after
every change so far.

The browser subscribe URL is relative, `/.well-known/mercure?...`, so it works from any host
the browser reached the app by.

---

## 7. Service Configuration (`tabularr.service`)

A packaged install sets no Mercure environment variable. `bin/provision.php` mints
`mercure_publisher_jwt_key` and `mercure_subscriber_jwt_key` into config.json, and
`bin/render-caddyfile.php` renders the hub block from the same two values. A second source
would hand the app one value and its consistency check another.

The unit sets these, beside memory tuning unrelated to Mercure:

```ini
TABULARR_DATA_DIR=/var/lib/tabularr
NO_PROXY=127.0.0.1,localhost,::1
no_proxy=127.0.0.1,localhost,::1
```

The server publishes to the loopback hub, which must not go through a proxy. The hub is served by
the same Caddy site as the pages on every install, so `MercureSettingsFactory` builds the address
it publishes to from the port the running server serves, as
`http://127.0.0.1:<port>/.well-known/mercure`, and changing the port moves the hub with it at the
restart that serves it. `ServedPort::rendered()` reads that port from the Caddyfile rendered into
the data root, which every install renders before its server starts, so an edit of `server.port`
that waits for its restart does not send the publishes to a port nothing serves yet. A data root
with no rendered Caddyfile and no `MERCURE_HUB_URL`, such as a development data root or a copy of
a database that a command such as `bin/migrate.php` runs on, has no hub of its own, so publishing
is off there. It never falls back to `server.port`, whose default, 7676, is the port of a
Tabularr installed on the same computer. config.json holds no hub address, and an upgrade removes
the `mercure_hub_url` an earlier installer wrote through `RetiredConfigKeysMigration`.
`TABULARR_DATA_DIR` resolves config.json. Drop-ins go in `/etc/default/tabularr` on Debian, Ubuntu, and Arch, or
`/etc/sysconfig/tabularr` on RHEL and Fedora, which the unit reads with `EnvironmentFile=-`.

These overrides serve a hub the install does not provision, such as the development server's,
whose Caddy listens on another port than its data root's config.json names:

```ini
MERCURE_HUB_URL=http://127.0.0.1:8351/.well-known/mercure
MERCURE_PUBLISHER_JWT_KEY=<publisher key>
MERCURE_SUBSCRIBER_JWT_KEY=<subscriber key>
```

The environment wins over config.json, as `MercureSettingsFactory::resolve()` decides. Each
value must equal the matching `jwt` key in the Caddyfile the hub runs. A prebuilt
`MERCURE_JWT` must be a Mercure 1 token with the issuer and audience of
[§8](#8-caddyfile-mercure-block).

## 8. Caddyfile Mercure Block

```caddyfile
mercure {
    issuer https://tabularr.invalid {
        publisher {
            jwt "<publisher_key>" HS256
        }
        subscriber {
            jwt "<subscriber_key>" HS256
        }
    }
    resource_identifier https://tabularr.invalid/.well-known/mercure
    cookie_name tabularr_mercure_<eight hex digits>
    transport bolt {
        path "<data root>/runtime/mercure-history.db"
        size 1000
    }
    drain_timeout 200ms
    subscriptions
}
```

A key containing a special character, `#` above all, is quoted. `MercureHubExampleTest` holds
this example to the directives of `Caddyfile.template`.

- The issuer, the audience in `resource_identifier`, and the cookie name come from
  `App\Config\Deployment\MercureHubIdentity`, which the app's tokens read too.
- Every token `MercureJwtSigner` mints is a Mercure 1 access token: a `typ: at+jwt` header,
  that `iss` and `aud`, an `exp`, and one authorization detail granting `publish` or
  `subscribe` on `*`. The hub answers 401 to a token with another `iss` or `aud`, with no
  `exp`, or typed `JWT`.
- The audience is pinned because the hub otherwise derives it from each request's host. The
  app publishes over loopback while a browser subscribes on whatever name it used. The
  reserved `.invalid` name is never resolved.
- The cookie name has no `__Secure-` prefix, because a browser drops such a cookie on a plain
  HTTP origin.
- The block has no `anonymous`. A browser subscribes with the cookie
  `App\Web\Security\MercureSubscriberCookie` sets after a request passes `AuthGuard`. With
  `anonymous`, any client that reaches the port could watch `/tasks`.
- The cookie's token lasts an hour, and the hub ends a subscription when it expires.
  `app/mercure-worker` renews the cookie through `/ui/session/live-updates-token` every 20
  minutes and before each reconnect, and a refused renewal stops live updates until a page
  loads again. docs/SECURITY.md "The Mercure hub" says why.
- A subscribe names each topic as `match=<topic>` and resumes with `last_event_id`. The hub
  answers a 0.x `topic=` with a 400.
- `transport bolt` keeps the last 1,000 updates for that resume in
  `runtime/mercure-history.db`, and `bin/provision.php` deletes the file before every start,
  because a restart closes every connection. `App\Config\Deployment\MercureHistoryReset` does
  it, and with it deletes `caddy/mercure.db`, where earlier versions let the hub keep its
  history in Caddy's data folder. Inside the data root that file always goes. In the Caddy
  folder of the server's account outside it, the file goes when the start runs as that
  account, the data root's earlier Caddyfile was the app's own with no history file named, and
  the file is a Bolt history of the app's topics. The installer runs as another account, so it
  leaves `runtime/earlier-hub-history.txt` for the next start to act on.
- `drain_timeout` ends every subscription within 200 ms once the server stops, each at a moment
  of its own, and the page connects to the next server. The hub alone ends one only at its write
  deadline, so without the line a stop with a page open waited for the whole `grace_period` and
  the hub then logged errors about the subscribers it cut. A reload of the Caddyfile drains none.
  [PROCESS_LIFECYCLE.md](PROCESS_LIFECYCLE.md#an-open-browser-tab-and-the-stop-budget) has the
  measurement.
- A history must never reach the hub large. Bolt without a `size` keeps every update for as
  long as the server runs, and Bolt never shrinks a file. Mercure 1.1.6 trims a history past
  its `size` in one write that holds the hub's lock, so every publish and presence query waits
  for it, and the trim's time grows faster than the history. On the bundled FrankenPHP 1.13.6
  on four cores, the first trim held the hub for 0.65 seconds at 20,000 updates, 12.6 seconds at
  80,000, 51 seconds at 160,000, and 28 minutes at 1.27 million, a 738 MB file. A first scan
  watched from the Media Table stores nearly two updates per file, a row insert and a scanning
  badge, so a large library reaches the last of these. A stop rolls the trim back, so the next
  start begins it again. With no `size`, the same 1.27 million updates published in
  9 ms at the median.
- `subscriptions` enables the presence API that [§9a](#9a-active-subscription-presence)
  reads. Without it every presence query fails, so fail-open deliveries continue and
  fail-closed badges stop.

### Mercure versions

The hub block needs Mercure 1.x, and `bin/render-caddyfile.php` reads the version from
`frankenphp build-info`. Mercure 0.x refuses the issuer block while parsing, so the render
exits 78 for it, for a later major version and for a binary with no Mercure.
`App\Config\Deployment\MercureModule` holds the rule. The app runs no compatibility mode, so
the `deprecated_topic` and `deprecated_claim` build tags do not matter.

Each FrankenPHP build picks its own Mercure version, so the FrankenPHP version does not
predict it. Measured from 2026-10-08:

| FrankenPHP build | Mercure | Served |
|---|---|---|
| Windows bundle 1.12.6 | 0.24.2 | No |
| apt `frankenphp 1.12.7+php85-1`, pkg.henderkes.com | 0.24.2 | No |
| apt `frankenphp 1.13.0+php85-1`, pkg.henderkes.com | 1.0.3 | Yes |
| Docker `dunglas/frankenphp:php8.5`, FrankenPHP 1.13.0 | 1.0.3 | Yes |
| Docker `dunglas/frankenphp:1.13.1-php8.5.11-trixie`, read 2026-10-11 | 1.1.1 | Yes |
| Docker `dunglas/frankenphp:1.13.2-php8.5.12-trixie`, read 2026-10-21 | 1.1.4 | Yes |
| Docker `dunglas/frankenphp:1.12.7-php8.5.11-trixie`, read 2026-10-11 | 0.24.2 | No |
| GitHub release `frankenphp-linux-x86_64` and `-gnu`, 1.12.7 | 1.0.3 | Yes |
| GitHub release `frankenphp-linux-x86_64`, 1.13.0 | 1.1.0 | Yes |
| GitHub release `frankenphp-linux-x86_64-gnu`, 1.13.2, read 2026-10-21 | 1.1.4 | Yes |
| `deploy/linux/build-frankenphp.sh`, 1.13.2, read 2026-11-12 | 1.1.4 | Yes |
| `deploy/linux/build-frankenphp.sh` on aarch64, 1.13.2, read 2026-11-13 | 1.1.4 | Yes |
| GitHub release `frankenphp-windows-x86_64.zip`, 1.13.2, read 2026-10-21 | 1.1.4 | Yes |
| `deploy/linux/build-frankenphp.sh`, 1.13.6, the runtime the Linux packages and the amd64 image pin, read 2026-11-21 | 1.1.6 | Yes |
| GitHub release `frankenphp-windows-x86_64.zip`, 1.13.6, the bundle the Windows installer pins, read 2026-11-21 | 1.1.6 | Yes |
| GitHub release `frankenphp-mac-arm64`, 1.13.6, the binary the Mac app pins, read from its strings 2026-11-21 | 1.1.6 | Not run |
| `deploy/linux/build-frankenphp.sh`, 1.14.1, the runtime the Linux packages and the amd64 image pin, read 2026-12-03 | 1.1.7 | Yes |
| `deploy/linux/build-frankenphp.sh` on aarch64, 1.14.1, the runtime the arm64 image pins, read 2026-12-03 | 1.1.7 | Not run |
| GitHub release `frankenphp-windows-x86_64.zip`, 1.14.1, the bundle the Windows installer pins, read 2026-12-03 | 1.1.7 | Yes |
| `deploy/macos/build-frankenphp.sh`, 1.14.1, the runtime the Mac app pins, read 2026-12-03 | 1.1.7 | Yes |
| `deploy/linux/build-frankenphp.sh`, 1.14.2, the runtime the Linux packages and the amd64 image pin, read 2026-12-17 | 1.1.9 | Yes |
| GitHub release `frankenphp-windows-x86_64.zip`, 1.14.2, the bundle the Windows installer pins, read 2026-12-17 | 1.1.9 | Yes |
| `deploy/linux/build-frankenphp.sh` on aarch64, 1.14.2, the runtime the arm64 image pins, read 2026-12-21 | 1.1.9 | Yes |
| `deploy/macos/build-frankenphp.sh`, 1.14.2, the runtime the Mac app pins, read 2026-12-21 | 1.1.9 | Yes |

The pinned 1.14.2 is the build the lab proves. An earlier 1.x passes the same rule and has
not been run against this block.

A render on another PHP, such as a hand-written unit's system PHP, cannot see the binary and
renders unchecked. `--frankenphp=<binary>` names it. `deploy/run-app.sh` renders again through
`frankenphp php-cli` before every start, so the file the server loads is always checked
against that server.

## 9. App-Side Behavior

- The publisher key comes from `MERCURE_PUBLISHER_JWT_KEY` or a prebuilt `MERCURE_JWT`, and
  without either from config.json's `mercure_publisher_jwt_key`.
- `MercureTransport` retries a 404 or 405 once with the other slash variant of the hub URL.
- The cancel endpoint answers success for a job already `completed`, `failed`, or `canceled`.

### 9a. Active-subscription presence

Before it publishes a per-consumer stream, the app asks the hub whether that topic has a live
subscriber, so a task nobody watches makes no per-file POST for that consumer.

- `mercure_subscriber_jwt_key`, or `MERCURE_SUBSCRIBER_JWT_KEY`, must equal the Caddy subscriber
  `jwt` key. Only `MercureSettingsFactory` resolves it, and the task worker inherits it through
  `MercureSettings::propagateToEnvironment()`.
- `MercurePresenceClient` signs a subscriber token for `*` and reads
  `GET /.well-known/mercure/subscriptions/exact/{topic}`. `CachedMercurePresence` caches each
  answer per worker, for 0.5 s on a `JobMonitor` topic and 1 s on a `Browser` topic, so a
  burst of events shares one probe.
- An unknown answer is cached for `MERCURE_PRESENCE_FAILURE_WINDOW_SECONDS`, 30 s, from when
  the failed probe returns. A hub that does not answer costs one timed-out probe and one
  warning per topic per window.
- A loopback hub that refuses the connection is the server's own listener while it starts or
  stops, when no page can be subscribed. Each worker flushes its start's events before the
  listener opens, and the background runner outlives it during a stop, so the transport and
  the presence client log that refusal at debug. The transport's circuit breaker still warns
  when such a hub stays down, after five refusals in a row that last
  `MERCURE_TRANSPORT_OWN_HUB_START_SECONDS`, 10 s, because the updates a start sends in one
  moment would otherwise open it and drop the live updates of the next 30 s.

| Policy | Publishes when | Covers |
|---|---|---|
| `PresencePolicy::FailOpen` | The topic is not known to be empty | The task summary, the monitor stream, and row mutations |
| `PresencePolicy::FailClosed` | A subscriber is known to be present | The Media Table's row badges |

An unreachable presence API or an unset subscriber key leaves presence unknown, where fail-open
still delivers and fail-closed suppresses. Each topic has one kind of consumer, so a present
answer is unambiguous: `/media/rows` means a Media Table is open, `/tasks/{id}/files` means
that job's monitor is open.

### 9b. The retired config keys

`mercure_publisher_key` and `mercure_subscriber_key` do not exist in config.json. They
duplicated the `_jwt_key` values, and nothing read them once `SecretProvisioner` minted the
jwt keys.

- `.config.json.template` does not seed them.
- `App\Config\Migration\MercureLegacyKeyMigration` deletes them from an existing document at
  boot. Where the jwt key beside a retired one is empty, the jwt key inherits the value first,
  so the key Caddy expects is unchanged. The move is logged at `notice`, without the value.
- On Linux, `deploy/run-app.sh` runs `bin/provision.php` before every start, so an empty jwt
  key is already minted when the migration runs. The migration also runs on a CLI boot, which
  is what protects the only copy of a key on a shape that does not provision first.
- Nothing reads the old keys, and neither returns as an alias.
- `MERCURE_PUBLISHER_JWT_KEY` and `MERCURE_SUBSCRIBER_JWT_KEY` are also how the app hands a key
  to a child process. `MercureSettings::propagateToEnvironment()` exports both, and every
  launcher forwards the publisher key. The shipped unit sets neither, because config.json owns
  them.

## 10. Troubleshooting: Live Updates Broken

### Symptoms

- Tasks run in the logs, but the sidebar and the task panel do not change.
- The page changes only after a refresh.
- The browser console shows stream errors.
- The app logs show Mercure publish errors, such as HTTP 404 or 405, or
  `Could not resolve host`.

### Triage Map

| Error | Cause | Fix |
|---|---|---|
| `Could not resolve host ...` | Bad publish host | Publish to loopback `127.0.0.1` |
| `Hub rejected publish ... http=404` | Wrong endpoint path, host, or proxy route | Check that the Caddyfile's site port is `server.port`, `MERCURE_HUB_URL` when it is set, and the proxy bypass |
| `Hub rejected publish ... http=405` | Endpoint path variant | Check the slash variant and the Caddyfile's mercure block |
| `Hub rejected publish ... http=401` | Token and hub disagree | Compare the keys, issuer, and audience with §8 |

### Recovery Checklist

1. Search the app log for the `MercureDiag` channel and read the final publish URL and the
   HTTP response.
2. Check the unit's environment with `systemctl show tabularr -p Environment`.
3. Restart with `systemctl restart tabularr`, and follow the journal with
   `journalctl -u tabularr -f`.
4. Validate the rendered Caddyfile as the service user:

```bash
sudo -u tabularr /opt/tabularr/runtime/frankenphp/frankenphp validate --config /var/lib/tabularr/runtime/Caddyfile
```

Caddy validation can report a Mercure bolt database timeout or lock when the running server
holds it. The running server's behavior is the authority.
