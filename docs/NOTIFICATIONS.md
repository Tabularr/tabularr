---
covers:
  - src/Notifications
  - src/Core/Events/OutboxFlush.php
  - src/Web/Api/V1/Notifications
  - src/Web/Controllers/NotificationController.php
  - src/Web/Services/Notifications
  - src/Web/Routing/NotificationRoutes.php
  - src/Tasks/Execution/Support/TaskEndNotifier.php
  - src/Tasks/Batch/Progress/TaskFileChangeNotifier.php
  - src/Tasks/System/ScanNotifier.php
  - src/Library/Identity/AddedTitleRepository.php
  - bin/notification-worker.php
  - page:Settings.Notifications
---

# Notifications

The app sends its own events to the targets on Settings → Notifications: a webhook, a script,
Discord, ntfy, or Apprise. An event is raised where its work commits, held in memory, and written
as one delivery per subscribed target when the process flushes. A separate sender process takes
each delivery to its target, so a slow receiver never slows a page, a task, or the runner.

The payloads are the API's resource shapes inside one envelope, and the `webhooks` section of
`api/openapi.yaml` describes each type. [API.md](API.md#outgoing-notifications) holds the
receiver's side of the contract. The website's Notifications guide is the user's side.

## The path of an event

| Step | Where | What happens |
|---|---|---|
| Raise | A raise site calls `NotificationOutbox::raise()` | The event's type, subject IDs, and sentence go into memory. A type no enabled target wants returns at once. |
| Flush | `EventFlusher` calls the `OutboxFlush` port, `NotificationFlusher` | Each event's `data` is rendered once per path dialect through `NotificationPayloads`, each target's conditions are applied, and one `runtime.notification_deliveries` row is written per target under the caps. |
| Start | `NotificationSenderLauncher::startIfIdle()` | A flush that wrote a row spawns `bin/notification-worker.php` detached when the lock is free. |
| Send | `NotificationWorker` and `NotificationSender` | The sender claims each due head and sends it through the target type's sender. |
| Retry | `NotificationDispatchDuty` in the background runner | Every 10 s the duty reads the earliest due head and starts a sender when one is due and none runs. |

A raise writes only memory and a flush writes only rows, so no raise site waits on a receiver,
a script, or the network. The flush runs at the four points `EventFlusher` already runs at, the end
of a runner pass, the end of a worker job, the end of a web request, and CLI shutdown. A batch
task also writes the outbox after each batch through `OutboxFlush::flushDuringRun()`, so a long
run's file events leave as it goes. That write holds what it dropped, and the run's next full
flush reports one warning per target with the run's total.

An event whose files count as named in the main database is kept before that, through
`NotificationFlusher::keep()`, which writes one event's deliveries at once and answers whether every
target that wants it has one. The raise site gives the event its ID and stores the ID first, so a
process that ends before the record raises the same event again, and the unique event and target of
a delivery keep it to one. `episode.mismatch` is the one event raised so.

## The event catalog

`NotificationEventType` holds the catalog, and `NotificationCatalogMatchesTheSpecTest` holds it to
the `webhooks` section.

| Type | Raised by | When |
|---|---|---|
| `task.finished` | `TaskEndNotifier`, from `TaskJobLifecycleRepository::markFinished()` | The first terminal write of a job sets `completed` |
| `task.failed` | `TaskEndNotifier` | The first terminal write sets `failed` or `completed_with_errors` |
| `file.changed` | `TaskFileChangeNotifier`, after `OutputFileReconciler` | A batch persists a `MediaMutationFact`, one event per fact |
| `title.added` | `ScanNotifier` with `AddedTitleRepository` | A completed scan added titles, under the first-scan rule and a cap of 100 |
| `scan.finished` | `ScanNotifier` | A scan task completes |
| `health.alert` | `HealthNotificationDuty` in the runner | A problem appears, a dismissable problem gets a new fingerprint, or another connection becomes unavailable. A reminder never matches, because `NotificationConditions` lets only a warning or an error through |
| `episode.mismatch` | `EpisodeMismatchNotifier`, at the end of a scan and of a media server sync | A media server has shown files wrong for an hour that no event has named, one event per media server that is on and read since it was turned on |
| `update.available` | `UpdateService::check()` | The feed's release is newer than the running one and than the last one recorded |
| `test` | `NotificationController::test()` | Send Test |

- An event only a connection can raise names it in `NotificationEventType::connectionNeed()`, as
  `episode.mismatch` names a media server. While `ProviderAvailability::meets()` says no usable
  connection serves it, the target dialog shows the event with its need, such as "Needs a media
  server", and its box cannot be checked, while a target that already receives it keeps it.
- A canceled job raises nothing. A raise in `markFinished()` happens only on the write that changed
  the row, so a lost second write raises nothing either.
- The task raise carries a fallback sentence, and `TaskRunEventRecorder` rewords it with the Events
  page's sentence through `NotificationOutbox::reword()` before the flush.
- A library's first scan announces no title. A library counts as first scanned when every live
  title it holds is above the scan's starting `MAX(media_titles.id)`. `scan.finished` carries
  `titlesAdded` and `titlesNotAnnounced`.
- `title.added` reads only titles in the scan's own changed-title ledger and libraries, because two
  scans can run at once.
- The health duty compares the visible issues with `runtime.notification_seen_health_issues` every
  60 s, and skips its reads when no target wants `health.alert`. An issue with `HealthIssueParts`,
  which is the one of the unavailable connections, has a row for each connection too, under the
  issue's key, `#`, and the connection's key, with the start of its outage. An alert names only the
  connections whose outage has no such row, so a second connection that goes down has an alert of its
  own, two found in one pass share one, and one that comes back sends nothing. A rename, a restart,
  and a pass that could not read the connections announce nothing again. A table from a version that
  kept the issue alone announces only an outage that began after it was last written.
- A check that reads what the web server saw, such as the sightings behind
  `security.loopback_relay`, `security.plain_http_visitors`, and `security.untrusted_proxy`, keys
  it to `ServerProcess::launchKey()`. The runner inherits the launch ID from the server that
  started it, so it sees that server's rows.

## The envelope and the payload

`NotificationEnvelope` builds the body: `id`, a ULID shared by every target, `type`,
`apiVersion`, `occurredAt`, `message`, `app`, and `data`. `message` is one sentence and never empty.
Every sentence of the envelope is plain words, because `NameMark::plain()` takes out the two
characters that mark a name in a sentence the page draws, which a receiver would otherwise keep: the
envelope writes `message` plain, and the v1 resources write the sentences of `data` plain, such as a
job's `errorMessage`. A path, a file name, a folder name, or a title in `data` keeps every character
it is stored with, U+2061 and U+2062 included, so a script that sends it back to the API names the
same file.
Beside the IDs, `data` carries the names a message shows, read at the flush: a file change's
`taskName`, `title`, `entries`, and `library`, a title's `library`, and a scan's `libraries`. A task's
`targetPathsAfterRun` maps each target path to the path of the version the run wrote, read from
`runtime.job_files` for the target paths alone, so the read grows with the paths the event names
rather than with every file the run wrote. A run that takes copies of videos that wait in Staged
Files, which Edit Subtitle Tracks in Staged Files does, also carries `stagedCopyVideos`, the video in
the library of each copy by its target path, which `StagedCopyVideos` reads from the run's plan.

`NotificationPayloads` is the port, and `App\Web\Api\V1\Notifications\V1NotificationPayloads`
implements it with the v1 resource classes, so no resource shape has a second producer. The
kernel binds it. A Script target reads the server's paths. A webhook reads the install's Path
Translation table and then its own path rules, through `CallerPathTranslator`.

The body is rendered at the flush and stored with the delivery. A retry sends the same bytes, and
the Deliveries log shows what was sent. The chat types build their message at send time from the
stored envelope and the current Tabularr Address.

## Targets

A target type is declared the way a connection type is. `NotificationTargetModule` lists its
`NotificationTargetDescriptor`s and the `NotificationTargetSender` services, and
the constructor of `NotificationTargetTypes` refuses a malformed or duplicate kind at boot.
`CoreDefinitions::NOTIFICATION_TARGET_MODULES` lists the modules.

| Kind | Group | Sends |
|---|---|---|
| `webhook` | Webhook | The envelope as JSON, signed by `WebhookSignature` |
| `discord` | Chat and Push | One embed: the title linking to the app, the sentence, a field per fact, a Links field, which holds the app link instead when its host is one name, such as `tabularr`, because Discord refuses that as an embed's url, the tone's color, the app and version as the footer, and `occurredAt` as the timestamp. Markdown is escaped, with the period of a number that starts a line, `allowed_mentions` is empty, and each value is cut to its embed limit before the description gives way to the 6,000 total. The optional `postAs` goes as `username`, in place of the webhook's own name |
| `ntfy` | Chat and Push | `topic`, `title`, the sentence, and a Markdown list of the facts as `message` with `markdown: true`, cut to 4,096 bytes, an emoji tag for the tone, `priority` 4 for a failure, `click`, and view actions for the app and the extra links, three at most, posted to the server's root. Markdown is escaped, with a `-`, `+`, or `=` and a number's period or parenthesis that starts a line |
| `apprise` | Chat and Push | `title`, cut to 256 characters, a `body` of the sentence, one "Label: value" line per fact and the app link, cut to 8,192 characters with the sentence giving way first, `type` from the tone, `format: text` and the optional `tag`, to `/notify/{key}`. Apprise's Discord service sends the text as content that pings, so each `@` and `<` in user text carries a zero-width space |
| `script` | Script | The envelope on standard input and its key fields in the environment |

`ChatNotification` reads the title, the sentence, the `NotificationTone`, the link, the facts,
the extra links, the moment, and the app for the three chat types. The title is the option name, a
colon, and the subject `ChatNotificationFacts` reads, such as "Scan Finished: Library Scan", and a
fact that repeats the subject is left out. Every chat type shows the same facts.

The link opens the page about the event. A task event opens its run, and a health alert opens
Settings → Status. A `title.added` message, and a `file.changed` message about one file, open
the title at `/media/title/{id}/{name}` with that file selected, so the link still works after
the title moves. `App\Core\TitlePage` builds that address. A `file.changed` summary of many files
opens the run that changed them.

A `title.added` or `file.changed` message attaches the title's poster as a file, so nothing on
the server has to be reachable from the internet. `NotificationPosters` is the port the senders
ask, and `CachedTitleArtwork` answers it through the artwork cache the pages read, so a message
shows the poster a page shows. `ChatPoster::fit()` keeps it within the chat type's limit and
writes a larger one again as a narrower JPEG, which needs the GD extension. A poster that cannot
fit, one over 25 megapixels, which GD would decode whole, or a title with none, leaves the
message as it was.

A poster the cache lacks is found within the round's budget,
`NOTIFICATIONS_POSTER_BUDGET_SECONDS`. Every claim of a round is taken at its start, so a chat
type's time limit is the request's 15 s and the budget, and its claim holds through both. The
artwork walk asks no further source once the budget is spent, and a media manager's walk of its
file names stops after the request in flight. A message's read records no miss, so a title whose
sources have no poster yet, such as one Plex has not read, keeps asking on its pages.

| Kind | Poster | Limit | A refusal |
|---|---|---|---|
| `discord` | Multipart, the message as `payload_json` and the poster as `files[0]`, named in the embed's thumbnail as `attachment://` and the file's name, such as `poster.jpg` | 10 MiB | 400, 413 |
| `ntfy` | The poster as the body of a publish to the topic's address, with the title, message, tags, priority, click, and actions in `X-` headers, each value that is not plain ASCII written as an RFC 2047 word | 15 MiB | 400, 413 |
| `apprise` | Multipart, the JSON body's fields and the poster as `attach` | 5 MiB | 400, 413 |

A request with a poster carries the same message without it. When the receiver answers with one
of the type's refusals, each an answer that proves nothing was posted, the sender sends the plain
message at once in the same round, writes its answer under the one attempt, and logs a notice.
An ntfy server with attachments off answers 400, and one over its size or quota answers 413.
Apprise's 424 is no refusal, because some of its services received the message. ntfy reads a
backslash and an `n` in a header message as a line break, so the header message writes an escaped
backslash before an `n` as `&#92;`, which ntfy's Markdown shows as the backslash.

| Event | Subject | Facts | Extra links |
|---|---|---|---|
| `task.finished`, `task.failed` | The task's name | Started By, Duration, Files, Target, and Error when it differs from the sentence | None |
| `scan.finished` | The task's name | Started By, Duration, Files, Titles Added, Library, Folder | None |
| `file.changed` | The title and episode, such as "Mushi-Shi (2005) S01E26" | Task, Change, Size, Library | None |
| `title.added` | The title and year | Kind, Runtime, Rated, Genres, Ratings, Library | IMDb, TMDB |
| `health.alert` | The issue's title | Severity, Details | None |
| `episode.mismatch` | The media server's name | Series, Shows Another Episode, Not Matched | None |
| `update.available` | The latest version | Running, Channel | Release Notes |
| `test` | The target's name | None | None |

Started By names who started the run from the job's `origin`, through
`ChatNotificationFacts::STARTED_BY` or the connection type's name: You for a person, also for
Read Detailed MediaInfo and Run Again, Command Line, Schedule, API, Trigger for a script trigger, or the app or connection that set it going. A
`triggerSource` label that differs from the origin follows in parentheses, as in "API
(servarr)", so an API call labeled `manual` never reads "You". An envelope with no origin leaves
Started By out.

Target and Folder name the first path's last segment and "and N more". Target reads
`targetPathsAfterRun`, so a file the run renamed shows its new name, and names a copy that waits in
Staged Files by its video's file name and "in Staged Files", from `stagedCopyVideos`, because the copy
waits under a name Tabularr gave it. A `file.changed` sentence,
and its `fileName`, name the file as it is after the run: the first version the change produced,
or the version a trash, a removal, or a split ended. A split names the file that was split, as in
"split Show - S01E25-E26.mkv", because its parts are several files that replace the one a person
knows, and `files` lists the parts. A rename names the file before it too, as in
"renamed a.mkv to b.mkv", and an added sidecar names itself.

`ChatMessageChoices` holds what a chat or push target chose per event under its
`settings.messages`: the facts it leaves out, by the names `ChatNotificationFacts::FACTS` lists,
and the template its sentence is written from. A template writes a value as `{name}`, from
`message`, `subject`, the event's fact names, and its `ChatNotificationFacts::TEMPLATE_NAMES`, and
the default `{message}` is the envelope's sentence. File Changed's `{file_count}` and
`{file_names}` are one and the file's name for a single change, and the run's count and first
three names for a summary. A save refuses a name the event does not carry, a template that writes
only blanks sends the sentence, and the template's own words are escaped like every value, so a
template formats nothing. The title, the links, and the webhook and script payloads never change.
An import of a bundle older than format 10 carries no choices, so an existing target keeps its
own, and a Webhook or Script target never stores any.

A chat or push target receives a run's file changes as one message. `NotificationFlusher` holds
each `file.changed` such a target would receive, by target and job, and the process's next full
flush, which ends the run, writes one summary per target and run ahead of that flush's other
events. The summary is titled "Files Changed by Task" and the task, names the first three files
and "and N more" in its sentence, and counts each change kind. When every file of the run
belongs to one title, the summary names that title and carries its poster. The flusher reads
the titles through `NotificationPayloads::titlesOf()` a batch of
`NOTIFICATION_SUMMARY_TITLE_BATCH` files at a time, when the batch fills and when the run ends,
and keeps only the distinct titles it found, so a run of any size holds at most one batch of
file IDs. Once the files belong to two titles, or one belongs to none, it holds no more IDs. A
run that changed one file sends that file's own
event, rendered when it was held, so it names what was true at the change. A webhook or script
target still receives every `file.changed`. A process that dies mid-run loses the summary, as
it loses the events its outbox holds.

`NotificationAddress` turns a user name and password in an address into a Basic
`Authorization` header. Every sender answers `refusal()`, which the save, the switch, Send Test, and
the sender share.

### Secrets

A target's address, headers, ntfy token, and signing secret live in `secrets_json`. The page holds
flags and reveals one value through a CSRF-protected POST, and a log line names the target, never
its address. A settings bundle carries a target without its secrets, and it arrives switched off.
[SECURITY.md](SECURITY.md) holds the reveal table and the bundle rule.

### Scripts

A Script target runs a file from `TABULARR_DATA_DIR/scripts/`, which `HandFilledFolder` governs as it
governs `TABULARR_DATA_DIR/tasks/`. The app lists the folder and never writes to it.

| Rule | Detail |
|---|---|
| The file | Named without a path. A subfolder, `..`, or a link out of the folder is refused. |
| POSIX | The executable bit and a `#!` line or the ELF magic, checked at save and before each run, because `posix_spawn` gives no fallback to `/bin/sh` |
| Windows | `.exe`, `.cmd`, `.bat`, and `.ps1`. A batch file whose path holds `%` is refused, because cmd.exe expands it. |
| The run | No arguments, the folder as its working directory, the envelope in a file on standard input, and output to files with an 8 KB tail kept |
| The environment | `TABULARR_EVENT_ID`, `TABULARR_EVENT_TYPE`, `TABULARR_EVENT_MESSAGE`, and the subject's IDs and server paths, as `ScriptEnvironment` lists. A path whose name is not UTF-8 is left out, because the envelope holds U+FFFD in it and it would name another file |
| The answer | Exit 0 delivers. Another code, or the time limit of 1 to 600 s, fails the attempt. |
| A changed file | Switching a target on stores the file's SHA-256. A different hash before a run switches the target off and fails the delivery unsent, and `notifications.script_changed` shows on Settings → Status. |

## The sender

`bin/notification-worker.php` runs `NotificationWorker`, which takes `NotificationSenderLock`, an
advisory `flock()` on `runtime/notifications.lock`, and runs `NotificationSender`.

- The lock is an economy. Each sender claims a delivery with one guarded UPDATE in
  `NotificationDeliveryRepository::claim()` and writes its result only under the same claim token,
  so two senders on a data root where `flock()` does not lock never send one delivery twice.
- A claim lapses after its target's own time limit plus 60 s, so a script's ten minutes are never
  taken back mid-run.
- Each target's oldest open delivery is its head, and its later deliveries wait behind it, during a
  retry's wait too. A `test` delivery is its own head and never waits.
- A round sends up to four webhook, Discord, ntfy, or Apprise heads at once through
  `HttpClient::postEach()`, one per target, then at most one script. A round ends when its slowest
  request ends, so a receiver that hangs holds the other targets for up to 15 s per attempt.
- A success makes every waiting delivery of its target due at once.
- The worker exits when nothing falls due in the next 10 s, or once 10 minutes have passed since it
  started, and the duty starts the next one. It prunes before it exits.

## Retries and limits

The limits are `public const` in `SettingsRegistry`, under `NOTIFICATIONS_`.

| Limit | Value |
|---|---|
| Events held in memory per process | 1,000, past which a raise is counted and dropped |
| A run's changed files held for its summary's title | 1,000, `NOTIFICATION_SUMMARY_TITLE_BATCH`, whose titles are then read |
| Waiting deliveries per target, and in all | 1,000 and 10,000, past which a new delivery is dropped with a warning |
| Webhook timeouts | 5 s to connect, 15 s in all |
| A receiver's answer | 1 MB, `NOTIFICATION_RESPONSE_MAX_BYTES`. A longer one fails the attempt, which is retried |
| Script time limit | 60 s by default, 1 to 600 s per target |
| Retries | After 1 minute, 5 minutes, 30 minutes, 2 hours, and 6 hours, then failed |
| `Retry-After` on a `429` or `503` | Waited out, rounded up, and one second added, at most 1 hour |
| An answer that fails at once | A `4xx` other than `408`, `425`, and `429` |
| Expiry | A delivery older than 24 hours at its next attempt fails |
| Body size | 256 KB, past which the delivery is stored failed |
| Kept | 7 days, and the latest 500 per target |

`NotificationRetryPolicy` reads each answer. An attempt that fails logs at notice, and a delivery
that fails for good logs one warning, which becomes one Events row.

## Health

| Key | Shows when |
|---|---|
| `notifications.target_failing` | A target's oldest unsent delivery has been failing for an hour, or its latest three deliveries failed for good |
| `notifications.script_changed` | The sender switched a Script target off because its file changed |

Each delivery stores `failing_since`, the time of its first failed attempt. A delivery that fails
for good hands its time to the target's next open delivery, and a success clears it on every open
delivery of the target. The attempts run at 0, 1, 6, and 36 minutes, so the hour falls before the
fifth attempt and the warning comes from time alone.

## Storage

| Table | Database | Holds |
|---|---|---|
| `notification_targets` | Main | Name, kind, switch, settings, secrets, path rules, and a script's file name and SHA-256 |
| `notification_subscriptions` | Main | One row per target and event type, with its conditions |
| `notification_deliveries` | runtime | One row per event and target: body, state, attempts, next attempt, last status and error, duration, `failing_since`, `message_id`, and the claim |
| `notification_seen_health_issues` | runtime | The issue keys and fingerprints the health duty last saw, and a row for each unavailable connection with the start of its outage |

Losing `runtime.db` loses the waiting deliveries and the log, and the health duty raises each
current issue once more. `NotificationConditions` holds each type's allowlist of conditions and
their defaults, and a condition a stored row lacks takes its default at the flush.

## Adding a target type

1. Add a folder under `src/Notifications` with a module, a descriptor in a `NotificationTargetGroup`,
   and a sender, and list the module in `CoreDefinitions::NOTIFICATION_TARGET_MODULES`.
2. Give the dialog's rows the kind in `data-target-kind`, and teach `NotificationTargetForm` its
   secrets.
3. Record the service's request in `tests/Fixtures/Notifications` and test the shape against it.
4. A chat or push service names its logo key as the descriptor's `logo`. The key goes in
   `Logo::NOTIFICATION_SERVICE_KEYS` with its three files, its rule in `logo.css`, its two color
   tokens, and its line in the notices, which `LogoTest` and `ThirdPartyNoticesTest` check. A type
   without one shows its group's icon, through `NotificationTargetMark`.

## Adding an event type

1. Add the case to `NotificationEventType`, a named constructor to `NotificationEvent` and its
   conditions to `NotificationConditions`.
2. Add its entry under `webhooks` in `api/openapi.yaml` with an example, and render its `data` in
   `V1NotificationPayloads`.
3. Raise it after its work commits, and test the raise site through `NotificationRaiseSitesTest`.

A new type adds an option and breaks no receiver, because a receiver ignores a type it does not
know.

## Measured on lab guests, 2026-11-04

| Measurement | Result |
|---|---|
| 2,000 `file.changed` from one [Replace Special Characters in Filenames](../site/content/manual/rename-tasks/replace-special-characters-in-filenames.md) run to a receiver answering in 0.5 s | 1,070 queued and 930 dropped at the 1,000 cap, reported as one warning naming 930. All 1,070 arrived once each, in order, signed, over 575 s. |
| A receiver that never answers, under FrankenPHP worker mode | The attempt was cut at 15,001 ms. Settings → Notifications answered in 8 ms and `/api/health` in 2 ms meanwhile, and the runner renewed its lease on its 30 s beat. |
| Send Test to Discord, ntfy 2.37.2 with a token, Apprise API 2.0.2 with a tag | Answered 204, 200, and 200. Apprise without the tag answered 424 and failed at once. |
| A shell and a Python script on the `.deb`, a shell and a PHP script in the Docker image | Each ran as the service account from the scripts folder with exit 0 |
| A target whose receiver refuses connections, first failed at 03:05:04 | Attempts at 03:06:04, 03:11:05 and 03:41:05. `notifications.target_failing` showed at 04:05:04, and its `health.alert` reached five other targets at 04:05:24. |
| Every event to Discord, ntfy 2.37.2, and the Apprise API through ntfy, from the `.deb` with master's code, with the default and with custom templates | Each of the 8 kinds arrived at all three. Two titles and three single renames carried their posters, a run of 3 files and one of 2 arrived as one message each with the title's poster, and each template and hidden fact showed as chosen. |
| A Tabularr Address of one name, `http://tabularr:7676/`, as a Discord embed's url | Discord answered 400 to every message, `{"embeds": ["0"]}`. It takes an IP address, `localhost`, and every name with a dot inside it, and takes any address as a link in a field. |
