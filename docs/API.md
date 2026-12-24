---
covers:
  - api/openapi.yaml
  - src/Web/Api
  - src/Web/Routing/HookRoutes.php
  - src/Web/Controllers/TriggerHookController.php
  - src/Web/Security/ApiCors.php
  - src/Web/Security/PublicRouteRegistry.php
  - src/Auth/ApiTokenService.php
  - src/MediaManager/MediaManagerWebhookReader.php
  - src/Connections/Servarr/ServarrWebhookReader.php
  - src/Tasks/Triggers
  - web/assets/js/app/trigger-wizard.js
  - tools/openapi-build.php
  - page:Settings.Triggers
---

# The public API

This document is the contract of Tabularr's public HTTP API, for anyone integrating another
application with this one: its prefixes, its credentials and scopes, its conventions, how
paths are translated, and the webhook URLs under `/hooks`. `api/openapi.yaml` describes every
endpoint, its parameters and its shapes, and Tabularr serves it as JSON at
`/api/v1/openapi.json`. Where this document and the spec differ, the spec is right and this
document is a defect. [SECURITY.md](SECURITY.md) covers the access control around it.

## Four prefixes

Each prefix has one meaning, and only the first three are public.

| Prefix | Who calls it | Contract |
|---|---|---|
| `/api/v1/*` | Scripts, other tools, and the browser | Public, described by `openapi.yaml`, versioned |
| `/api/health` | Health probes | Public, anonymous, unversioned, answers only whether Tabularr serves |
| `/hooks/*` | Apps that send their own webhook payloads | Public, unversioned, URLs never change |
| `/ui/*` | Tabularr's own pages | Private, browser session only, undocumented, changes without notice |

`/plex-provider` is the one other path that answers without signing in, and only to the address's own
secret. It belongs to the Tabularr Metadata Provider, whose protocol Plex defines. See
[SECURITY.md](SECURITY.md).

Inbound webhooks sit outside the versioned API because another app defines their payload and
a user pastes their URL into that app. Neither may change when v1 becomes v2.

An endpoint belongs in v1 when an outside tool would want it in the same shape. An endpoint
shaped around a screen, such as a selection summary, an ids-in-range lookup, or a column
catalog, stays under `/ui/`. `OpenApiRouteInventoryTest` reads the real route table, holds
every v1 route to an operation of the spec, and fails on any route under `/api/` other than
`/api/v1/` and `/api/health`.

## Why the API exists

The SQLite databases have exactly one writing OS user, Tabularr's service account. External
callers reach Tabularr over HTTP and never touch the database files.

An external trigger that shelled out to `bin/run.php` would run the CLI as the caller's OS
user, such as `sonarr`. That user would then write the service account's WAL-mode SQLite
databases and hit `SQLITE_READONLY`, because the database files and their `-wal` and `-shm`
sidecars belong to the service account, and WAL recreates those sidecars on every checkpoint,
so a one-time `chmod` does not stick. A request instead is handled in-process by the running
Tabularr, so every database write happens as the database-owning user, and the task worker it
spawns runs as that same user.

## Authentication

A `/api/v1/*` request carries an API token or the browser's session, and a `/hooks/*` request
carries a token. The normal form is a bearer token:

```
Authorization: Bearer tbr_xxxxxxxx…
```

- Tokens are created and revoked in the web UI at Settings → Security. They are shown in
  full there and can be re-copied at any time, which is the model Sonarr, Radarr, and Plex
  use for their API keys. They are stored in plaintext by design and the token itself is
  the authentication lookup key. [SECURITY.md](SECURITY.md) says why hashing them beside a
  re-displayable copy bought nothing.
- Every token starts with `tbr_`. `ApiTokenService::verify()` refuses one without that prefix
  before any lookup, in each of the forms below.
- A `/hooks/*` URL also accepts the token as HTTP Basic credentials, because the Servarr apps
  and Bazarr can supply a username and password but cannot add a bearer header. For Basic,
  use the literal username `token` and the API token as the password. `/api/v1/*` accepts
  only the bearer header, and Basic never uses the browser account password.
- No route reads a token from the query string. A request whose only token is `?token=`
  answers `401` with a problem that says to send it as a header, because a sender stores that
  URL and a proxy logs it. Such a request is not counted toward the throttle below.
- A `/api/v1/*` request without a bearer token is the browser session's. It passes the
  sign-in gate and, on a request that changes something, the CSRF check, as any page request
  does, and it holds every scope. Scopes decide what a token can reach, and the session gate
  decides who reaches Tabularr at all. A request carrying a token needs no CSRF token, because
  a browser attaches no token on its own. `PublicRouteRegistry::carriesItsOwnCredential()`
  makes the split, and a Basic header does not count as a token there, because the Basic
  login method sends one on every browser request.
- `V1Auth` resolves either credential into one `V1Caller` with its scope set.
- Tokens may expire. The Expires field on the mint form offers Never, 30 days, 90 days, and
  1 year, and Never is the default, so a token minted without a thought goes on working. The
  date is fixed at mint time and cannot be extended. A token that has run out is replaced by
  a new one, which is also the moment to notice that the old one was still in something's
  configuration.
- A missing, blank, unknown, revoked, or expired token answers `401`. A valid token lacking
  the required scope answers `403`. The `401` does not say which of the five it was, because
  telling an unauthenticated caller whether a token exists, and whether it once worked, is a
  question it has no business asking.
- Failed tokens are throttled per token and per client address. Ten refusals of one token
  inside fifteen minutes, from any address, and the eleventh request with that token answers
  `429` with `Retry-After: 900` before the token is even looked up, while every other token
  from the same address is still answered. Fifty refused tokens from one address inside
  fifteen minutes, whatever the tokens, and every further request from that address answers
  `429` the same way. A request carrying no token at all is not counted,
  because an integration nobody has finished wiring up is a configuration mistake rather
  than a guess, and counting it would let one such client throttle every caller sharing its
  address behind a reverse proxy. A token that verifies clears only its own refusals, and the
  address's count ages out of the window, so a script fixed after nine bad tries with the
  right token works on its tenth, and a good token calling from the same address as wrong ones
  does not reset their count. The `429` carries no
  `WWW-Authenticate`: the status says stop, and a challenge header would invite the client
  to retry at once.
- Every refusal is logged at warning with the client address, the method, and the route. The
  presented token is never in that line, and never in any other. A refused trigger call with a
  token this installation never issued, at a trigger it does not have and at no old URL a
  settings file held, adds after them that an earlier installation's webhook still calls it and
  is removed in the calling app (`TriggerHookController::EARLIER_INSTALLATION_ADVICE`). The
  address part stays first, where a blocklist reads it. That includes a refused
  `?token=`, which is checked by a test that fires a trigger and then reads every log file
  Tabularr wrote.
- `/hooks/*`, and `/api/v1/*` with a bearer token, are exempt from the browser sign-in gate by
  design. `App\Web\Security\PublicRouteRegistry` lists them, so `AuthGuard` lets them
  through to `ApiAuthGuard`, which then demands the token. Without that exemption a machine
  caller's clean `401` would become an HTML redirect to `/login`, and no token could satisfy
  it. The exemption is one-way, because a token grants nothing outside `/api/v1/*` and
  `/hooks/*`, so a `tasks:read` token cannot read `/ui/media` or stream a file through the
  player. See [SECURITY.md](SECURITY.md).
- A request that carries a valid token is served under any host name, such as a Compose
  service name or `host.docker.internal`, and the browser session's requests are served only
  under Tabularr's own names. SECURITY.md "Requests with an API token" says why.
- A new install whose claim code was turned on answers every `/api/v1/*` call but the spec with a
  `forbidden` problem until its claim code is entered. No token exists before then. See SECURITY.md
  "The optional claim code".

### Scopes

A token holds any subset of nine scopes, chosen when it is minted. Each operation in the spec
names the one it needs in `x-required-scope`.

| Scope | Grants |
|---|---|
| `system:read` | Status, health, events, and connections without secrets |
| `library:read` | Libraries, titles, volumes, entries, files, histories, tags, and searches |
| `library:write` | Scans, rescans, trash, and restore |
| `tags:write` | Creating, editing, and deleting tags, and a title's tag set |
| `files:download` | A file's bytes |
| `tasks:read` | Tasks, jobs, task presets, and triggers |
| `tasks:run` | Launching, canceling, and retrying jobs of the tasks `GET /tasks` lists |
| `tasks:manage` | Creating, editing, and deleting task presets and triggers |
| `triggers:fire` | Firing the triggers bound to the token, under `/hooks/` only |

A `triggers:fire` token fires the triggers bound to it and nothing else. Settings, tokens,
backups, power controls, and streaming have no scope and stay out of the API, because a token
that could mint tokens or change security settings would escalate itself.

## Conventions

### URLs and methods

- A collection is a plural noun in kebab case, such as `/titles` or `/task-presets`, and an
  item is its collection and its ID, such as `/titles/{id}`.
- Nesting stops at one level, and only for a strict child, such as `/titles/{id}/files`.
- An action that is not a create, read, update, or delete is a `POST` to a verb under its
  item, such as `/jobs/{id}/cancel`.
- `GET` reads, `POST` creates or acts, `PATCH` updates, and `DELETE` removes. v1 takes no
  `PUT`, because every update is partial.

### Response shape

A success carries its value under `data`, and a list adds a `page` block. The HTTP status is
the success flag, so there is no `ok` field.

```jsonc
// one resource
{ "data": { … } }
// a list
{ "data": [ … ], "page": { "limit": 50, "nextCursor": "eyJpZCI6OH0", "total": 120 } }
```

A refusal is an RFC 9457 problem, sent as `application/problem+json`:

```jsonc
{ "type": "about:blank", "title": "Bad Request", "status": 400,
  "code": "validation_failed", "detail": "The body takes taskKey, presetUids, …",
  "requestId": "…", "errors": [ { "field": "/targetPath", "code": "unknown_field", "message": "…" } ] }
```

A client branches on `code`, whose values the spec lists under `ErrorCode`. `type` is
`about:blank`, which RFC 9457 reads as the status alone, and `title` is the status's reason
phrase. `V1Responder::problem()` takes only an `App\Web\Api\V1\Http\ErrorCode`, so the enum is
the set of codes the API can answer, and `OpenApiDocumentTest` compares it with the spec.

Every answer `V1Responder` writes, which covers the API and the hooks, carries the request's
ID in its `X-Request-Id` header, and every log line the request wrote names it as `[req=…]`,
so a user quotes one ID in a bug report. Every web request gets an ID of 16 hex characters,
which `RequestLogContext` holds for the logger, and only these answers send it back.

| Status | `code` | When |
|---|---|---|
| `400` | `validation_failed` | A query parameter or a body field the operation does not take, or a bad value. `errors` names each field by JSON Pointer |
| `400` | `bad_request` | A body that is not a JSON object |
| `400` | `task_launch_failed` | The task engine refused a launch, with its reason in `detail` |
| `401`, `403` | `unauthenticated`, `forbidden` | No valid credential, or a token without the scope |
| `403` | `csrf_failed` | A session request that changes something without the session's `X-CSRF-Token` |
| `404` | `not_found` | An ID that names nothing, or a path under `/api/v1/` or `/hooks/` that no endpoint serves |
| `405` | `method_not_allowed` | A path called with a method it does not take, with `Allow` |
| `409` | `conflict` | The resource's state refuses the request, such as a built-in preset or a file version that has ended |
| `409` | `idempotency_key_in_use` | An `Idempotency-Key` whose first request still runs, with `Retry-After` |
| `413` | `content_too_large` | A body larger than 8 MB, `SettingsRegistry::REQUEST_BODY_MAX_BYTES`, whatever credential came with it. It is not read. After the token check, a smaller body that needs more memory to decode than Tabularr has left, or in which one object has more than 20,000 members |
| `422` | `idempotency_key_reused` | An `Idempotency-Key` sent with another method, path, or body |
| `429` | `throttled` | Too many refusals of one token, or of any token from one address, with `Retry-After` |
| `500` | `internal_error` | The database or the disk failed a read or a write, and the log names the request ID |
| `503` | `auth_misconfigured` | Sign-in is on with no account to sign in with |
| `503` | `unavailable` | The install lacks what the request needs, such as the API description, the drive that holds a file's bytes does not answer, or Optimize Databases compacts a database |

A create answers `201` with the resource and its `Location`, and a delete answers `204` with
no body. An edit is a `PATCH` with a JSON Merge Patch, RFC 7396, sent as
`application/merge-patch+json` or `application/json`: a field left out keeps its value, and
`null` clears it.

### Names and values

| Element | Rule |
|---|---|
| Field names and query parameters | camelCase |
| Timestamps | RFC 3339 in UTC with a `Z`, in fields ending `At` |
| Measures | Numbers, with the unit at the end of the name: `Seconds`, `Ms`, `Bytes`, `BitsPerSecond`, `FramesPerSecond`, or `Hz`. A count names what it counts, and `percent` is its own unit |
| Flags | An adjective or a noun, such as `enabled`, `hidden`, `default`, or `dryRun`, never `isEnabled` |
| `kind` and `type` | `kind` is a media kind: a title's `movie`, `series`, or `album`, and a library folder's `movie`, `series`, or `music`. `type` is the kind of everything else, such as a connection's service, a library or a work folder, an event, or a notification |
| Enum values and error codes | Lowercase snake_case, also where Tabularr stores a word in kebab case, such as the origin `search_bar` |
| Absent values | `null`. A documented field is never left out |
| IDs | JSON numbers for row IDs, strings for keys and uids, which a settings import keeps. "IDs" below says which a resource has |
| Unknown request fields and query parameters | Refused with `400` `validation_failed`, so a typo is reported rather than ignored. `UnknownFieldsTest` sends one to every operation of the spec, in every object of its body |
| A query parameter named twice, sent as a list, or a filter with no value | Refused with `400` `validation_failed`, because PHP would read it as another value or as none |
| A body on an operation that takes none | Refused with `400`. An empty body and `{}` are no body |
| Unknown response fields | Ignored by a client, because v1 adds fields without a version change |

The database and the PHP code keep snake_case. The classes in `App\Web\Api\V1\Resources` are
the one place that maps one to the other, one class per resource.

### IDs

A resource is exposed only by an ID that survives what a caller can see happen to it.

- An `{id}` under `/api/v1/` is plain decimal digits. Any other spelling, such as `01`, `1e3`,
  or `1.5`, names nothing and answers `404`. Every v1 controller reads its IDs with
  `Request::getStrictRouteId()`, and `V1ReadsStrictRouteIdsTest` keeps it so. The UI's routes
  and the hooks keep `getRouteId()`, because a hook URL lives in another app's settings.
- A file ID names one version of a file, a `media_files` row. It survives a rescan of an
  unchanged file and nothing that changes the file: a rename, a move the scan detects, a
  change at the same path, or a task's output each make a new version. A caller follows a file
  across versions through its `titleId` and `itemId`, and `GET /files/{id}/history`.
- A task is named by its key, eight hex digits such as `5184af5c` for [Add Release Group Tags](../site/content/manual/connection-tasks/add-release-group-tags.md), minted
  once and never changed. `GET /tasks` lists each task's `key`, `handle`, and `name`, and
  `bin/run.php --list` prints the same three. The handle is the name in kebab case, which only
  the command line and log file names use.
- A task preset, a trigger, and a filter preset are named by their `uid`, which survives a rename
  and a settings bundle import. A trigger's hook URL carries it.
- A library, a connection, and a tag are named by their `key`, which Settings gives each and a
  settings bundle import keeps. A field that points at one, such as a title's `libraryKey`, a
  library path's `mediaManagerConnectionKey`, or a title's `manualTagKeys`, names the key. A tag
  group is named by its name, which is unique. A row number names none of them, so
  `GET /libraries/1` answers `404`. A folder of a library has no key, so a search condition on
  `file.library_folder` names it by its `path` in the caller's view, as `GET /libraries` lists it.
- A job's `presetUids` names the presets it ran with, beside `presetNames`, in the same order,
  and null for a preset deleted since.

### Paging, sorting and including

- Every list pages by cursor. `limit` defaults to 50 and stops at 500, and `cursor` is the
  `nextCursor` of the page before. A `nextCursor` of `null` is the last page, and a cursor
  serves only the sort and the search it was issued for. A cursor longer than 16,384 characters
  is longer than any page answers, and it answers `400` as a cursor that cannot be read does.
- There are no offsets, because an offset scan grows with the library and a cursor seek
  does not.
- `sort` takes a comma list from the list's allowlist, with `-` for descending, such as
  `sort=-addedAt,name`. A cursor carries the sort and the collection it was issued for, and a
  cursor read under another sort, or issued by another collection, answers `400`. One title's
  files and another title's files are two collections.
- `total` is present only when the request asks with `includeTotal=true`, on a list whose
  count is cheap.
- `include` names related resources from the resource's allowlist, such as
  `include=tags,volumes`. Large data, such as a file's MediaInfo or a job's log, is its own
  endpoint.

### Long work is a job

A request that starts work answers `202` with the job under `data` and its URL in
`Location`, such as `/api/v1/jobs/812`, and never waits for the work. That covers a launch,
a retry, a scan, a rescan, a trash, and a restore. `GET /api/v1/jobs/812` then reports its
`status`, `percent`, `counts`, `errorMessage`, and `finishedAt`. A launch the engine skips,
such as the same task already running for that path, answers `409` `conflict`. `counts` always
counts files. `unit` says whether the run reports by `file`, `season`, or `title`, which the task
declares, and a run that reports by season or title adds `unitCounts`, its seasons or titles in
each outcome, while `unitCounts` is null for a file run.

A launch that runs worse than usual still answers `202`, with a sentence for each reason in a
`warnings` list beside `data`. Today the one reason is a library whose first scan has not
finished, where the task reads each file first and finds no Sonarr, Radarr, Lidarr, or media server IDs.
A launch with nothing to warn about carries no `warnings` key.

A restore puts an ended version back on disk and makes it the live one, and a restore from a
trash on another filesystem copies the whole file, which is why it is a job too. The request
refuses the live version as `409`, and a version whose copy is gone from the trash fails its
job with the reason in `errorMessage`.

### Retrying a write with `Idempotency-Key`

A request that creates something or starts a job takes an `Idempotency-Key` header: a job
launch and a retry, a scan, a rescan, a trash, a restore, and a new tag, task preset, or
trigger. A script that lost the answer sends the same request with the same key, and is
answered with the first request's answer and `Idempotent-Replayed: true` instead of a second
job.

```bash
curl -X POST -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
     -H 'Idempotency-Key: 6f1c2a7e-sonarr-import-812' \
     -d '{"taskKey":"c0ffee12","targetPaths":["/media/TV/Show/S01E01.mkv"]}' \
     http://app:7676/api/v1/jobs
```

- A key is 1 to 255 visible ASCII characters, bare or in double quotes, and belongs to the
  token, or to the browser session, that sent it.
- A success is kept and replayed for a day, `SettingsRegistry::API_IDEMPOTENCY_KEPT_SECONDS`.
  A refusal is not kept, so the key can be sent again once the request is fixed.
- A replay keeps the first answer's status, body, `Content-Type`, and `Location`, and carries
  its own `X-Request-Id`, so the log line it points at is the replay's.
- The key with another method, path, or body answers `422` `idempotency_key_reused`. The body
  is compared with every object's members sorted by name and every list in its order, so a
  retry that builds the same object in another order is the same request.
- The key while its first request still runs answers `409` `idempotency_key_in_use` with
  `Retry-After`. A first request that never answered frees its key after five minutes,
  `SettingsRegistry::API_IDEMPOTENCY_PENDING_SECONDS`, so a crashed request does not hold it
  for the day.
- The first request takes the key with an insert, so of two racing requests one runs.
- A cancel repeats harmlessly, so it takes no key.

`IdempotentRequests` runs each write that takes the header, and `IdempotencyStore` keeps the
keys in `runtime.api_idempotency_keys`, so losing runtime.db loses only the replays.

### Downloading a file

`GET /api/v1/files/{id}/content` with `files:download` answers the version's bytes, with the
media type of its extension and its name in `Content-Disposition`. A live version is read where
it lives and an ended one from its trashed copy, through the checks the UI's player passes. A
version whose bytes are gone answers `404`.

`Range` asks for one byte range in lowercase `bytes`, such as `bytes=0-`, `bytes=100-199`, or
`bytes=-500`, which answers `206` with `Content-Range`. A range that starts past the end, or ends
before it starts, answers `416`. Any other `Range` header is ignored and the whole file answers
`200`: several ranges, another unit or `Bytes=`, `bytes=-0`, a space after `=`, a number of more
than 18 digits, or anything malformed. `HEAD` answers the headers alone, so a script can read the
size first.

A download runs as long as its bytes keep moving, however large the file. Under FrankenPHP
Tabularr checks the request and names the file, and the web server streams it, so a download holds
no PHP thread and has no time limit (`App\Web\Http\FileHandoff`). Under another server
`Response::serveFile()` streams 64 KB chunks and restarts the execution time limit at its
configured value on every chunk, because Windows counts that limit in wall time. A download
that stalls there for longer than the limit, 300 seconds by default, ends, and a range from the
last byte received picks it up. The download reads the version through `PlayableFileLocator`
and `Response::serveFile()`, the checks and the reader the UI's player uses.

### Calling the API from a web page on another origin

A browser lets a page read an answer from another origin only when the answer allows it. The
Allowed Origins field of Settings, Security lists the origins whose pages may, such as
`https://tools.example.com`, and is empty by default. A listed origin's preflight is answered
before the sign-in check, and its answers carry `Access-Control-Allow-Origin`. The answers never
allow credentials, so the browser sends no cookie and the page sends an API token as
`Authorization: Bearer`. A page reads only the headers `ApiCors::EXPOSED_HEADERS` lists, so a
header the API adds later joins that list. `/hooks/` and `/api/health` never answer another
origin. [SECURITY.md](SECURITY.md) "Browser access to the API" says why.

### Versioning

- `/api/v1` is a preview until Tabularr reaches 1.0, and `GET /system/status` reports
  `"api": {"version": "v1", "stability": "preview"}`.
- Until the first release v1 changes freely. From then until 1.0, a breaking change comes only in a
  MINOR release of Tabularr, and that release names it under Before You Update. Added endpoints,
  fields, and optional parameters come in any release.
- From 1.0 the stability is `stable`, and v1 changes only by adding endpoints, fields, and optional
  parameters.
- A breaking change then becomes v2, served beside v1, and the `Deprecation` and `Sunset` headers
  of RFC 9745 and RFC 8594 announce v1's end. Both join `ApiCors::EXPOSED_HEADERS` with the
  change that first sends them.
- A notification's payload is a v1 resource shape and follows the same rules.
- `/hooks/` URLs and `/api/health` carry no version, and do not change from 0.1.0-beta on.

## Paths are translated both ways

A path in a request is in the caller's view, and so is a path in an answer. A request path
passes through the token's own rules and then the install's Path Translation table on its
way to the server. An answer's path goes back through the same rules in reverse, the
install's table first and the token's rules second, so a caller reads paths in the dialect it
writes. That covers `targetPaths` on `POST /api/v1/jobs`, every path a trigger reads from its
request, `GET /files/lookup?path=`, the path conditions of a search, and every path a title, a
file, a library, or a job carries.

The Path Translation table lives at Settings → Media Table and is stored as
`path_mappings.client_mounts`. It is the same conversion `App\Config\Cli\CliArgsParser`
applies to `--file` and `--dir`.

- A path under a mapped root is rewritten, and a path under no mapped root passes through
  unchanged. An unmapped prefix is logged at debug level.
- With no rows configured nothing is translated. That is how a strict one-to-one setup is
  expressed, as an empty table rather than a switch to turn off.
- A browser session has no rules of its own, so its paths pass through the install's table
  alone, in both directions.
- A job's log is free text and keeps the server's paths, because translating inside it would
  rewrite whatever matched a rule.

- A file name on Linux can hold bytes that are not UTF-8, and JSON has no form for them. An answer
  and a notification write each as U+FFFD, the replacement character, and never fail over one. Such
  a path can name another file, so a caller takes the `id` for the file. `GET /files/lookup?path=`
  and a trigger's form field take the bytes percent-encoded, as any URL does. A request body that is not UTF-8 answers `400`.
- Every other character of a path, a file name, a folder name, or a title is answered as it is
  stored, U+2061 and U+2062 included, which Tabularr uses to mark a name in a sentence, so a caller
  that sends a path back names the same file. The sentences Tabularr wrote, such as an event's
  `message`, a job's `errorMessage`, a problem's `detail`, and each warning, are answered as plain
  words, because each resource writes them with `NameMark::plain()`; the answer's encoding changes
  no text.

`App\Web\Api\CallerPathTranslator` owns both directions, at the API boundary rather than in
`TaskLifecycleService`, because that service is shared with the web UI, which already speaks
server paths. `POST /api/v1/jobs/{id}/retry` re-runs a stored job's paths, which were
translated when the job was created, so it does not translate again.

There is one dialect per install. The table carries a single `ClientFilesystem`, Windows or
POSIX, so a caller whose paths are in a third dialect cannot be expressed by it. A
containerized app mounting the library at `/data` while the install's client is Windows is
such a caller, and it gets its own rules on its token instead.

### Per-token path mappings

A token may carry its own ordered `{remote, local}` prefix rules, the same shape a Servarr
connection's `path_mappings` use, applied by the same `PathMapper`. They are added when the
token is minted, either from Settings → Security → New Token → Path Mappings or in the
create-token panel of the trigger wizard on Settings → Triggers. They are left empty, which
is the norm, when the caller sees the same paths the server does.

They can be set only at mint time. There is no edit endpoint, so changing a token's mappings
means revoking it and creating a new one. A token that carries any lists them on its card in
Settings → Security, which is the only way to tell a mistranslating token from one with no
rules at all, because both launch the task and match nothing.

The path dialect is a property of the speaker, and the bearer token is what identifies the
speaker on every request. A library cannot know whether an incoming path came from a
containerized Bazarr or a native Sonarr, and the token does.

The order is fixed. The token's rules run first and the install-wide table second. The
specific rule narrows the path into the vocabulary the general table is written in, and
reversing it would ask the install-wide table to recognize a root only one caller ever uses.
Both passes are pass-through when nothing matches, so:

| Token rules | Global table | Result |
|-------------|--------------|--------|
| none | none | path used exactly as sent (strict 1:1) |
| none | configured | the install's client↔server topology applies |
| configured | none | the caller's dialect is resolved on its own |
| configured | configured | caller dialect → client root → server path |

A malformed `path_mappings` column decodes to no rules rather than failing the request,
because a caller must not go offline over a stored row it can neither see nor fix. It is
written to the log at warning level once per token per process, naming the token. Otherwise
translating nothing is indistinguishable from translating correctly until a task runs
against a path the server cannot see.

## Resources

The spec holds every endpoint with its parameters, its shapes, its allowlists, and its
answers. This table is the map.

| Resource | Paths under `/api/v1` | Read with | Change with |
|---|---|---|---|
| The spec | `GET /openapi.json` | no credential | |
| System | `GET /system/status`, `GET /system/health`, `GET /system/summary` | `system:read` | |
| Events | `GET /events` | `system:read` | |
| Connections | `GET /connections`, `GET /connections/{key}`, never an address or a key | `system:read` | |
| Libraries | `GET /libraries`, `GET /libraries/{key}`, `POST /libraries/{key}/scan` | `library:read` | `library:write` |
| Titles | `GET /titles`, `GET /titles/{id}`, `/volumes`, `/files`, `/history`, `POST /titles/{id}/rescan` | `library:read` | `library:write` |
| Volumes and entries | `GET /volumes/{id}`, `GET /volumes/{id}/entries`, `GET /entries/{id}` | `library:read` | |
| Files | `GET /files`, `GET /files/{id}`, `GET /files/lookup?path=`, `/mediainfo`, `/history`, `POST /files/{id}/trash`, `POST /files/{id}/restore` | `library:read` | `library:write` |
| File content | `GET /files/{id}/content`, with `Range` | `files:download` | |
| Tags | `GET /tags`, `GET /tags/{key}`, `POST`, `PATCH`, `DELETE`, `GET`, and `PATCH /titles/{id}/tags` | `library:read` | `tags:write` |
| Search | `POST /titles/search`, `POST /files/search`, `GET /filter-presets`, `GET /filter-presets/{uid}` | `library:read` | |
| Tasks | `GET /tasks`, `GET /tasks/{key}` | `tasks:read` | |
| Jobs | `GET /jobs`, `GET /jobs/{id}`, `/files`, `/log`, `POST /jobs`, `POST /jobs/{id}/cancel`, `POST /jobs/{id}/retry` | `tasks:read` | `tasks:run` |
| Task presets | `GET /task-presets`, `GET /task-presets/{uid}`, `POST`, `PATCH`, `DELETE` | `tasks:read` | `tasks:manage` |
| Triggers | `GET /triggers`, `GET /triggers/{uid}`, `POST`, `PATCH`, `DELETE` | `tasks:read` | `tasks:manage` |

Each write calls the service its button in the UI calls, so a write through the API and a
write through the UI cannot behave differently.

- A create answers `201` with the resource and its `Location`, and a delete answers `204`. A
  delete the service refuses answers `409` `conflict`, such as a built-in preset, a preset a
  schedule or a trigger uses, or a tag something still uses. A create or an edit the service
  refuses answers `validation_failed`.
- A scan and a rescan take an optional body, `{"mode": "scan"}` or `"scan_and_update"`. A
  library defaults to `scan` and a title to `scan_and_update`, as the UI's buttons do. A
  title with no folder answers `409`, because a scan of no folder would run over every
  library.
- A trash of a version that has ended answers `409`, because the task would resolve its old
  path, where its successor may now live.
- `PATCH /titles/{id}/tags` takes `{"manualTagKeys": [...]}` and answers the title's tags. A
  merge patch can only replace a list, so the set is an object. The media manager's tags of a
  title stay out of the API, because changing them writes to Sonarr or Radarr.
- An album that holds two releases, such as an original and a deluxe edition, can have two discs
  of one number. A volume's `release` tells them apart: it is the release's MusicBrainz release
  ID, or its album tag where its files have no such ID. It is `null` for a disc of the album's
  own release, the one that holds most of its songs, and for every season. An entry of a
  `file.changed` notification has the same value as `volumeRelease`, beside `volumeNumber`.
- A title tag's `sources` names what turned the tag on last, as one entry: `manual` for a
  person or Tabularr, `rule`, or `integration` for a connection. A tag is one state for a title,
  so the list never holds two entries, and its name stays a list so a client of version 1 reads
  it as before.
- A `color` or `icon` sent in a tag `PATCH` stops the tag following its group's, as setting
  either in the tag editor does.
- An option the task does not declare is refused as `unknown_field` at `/options/<name>`, in a
  preset and in a launch. A value that is not of the type `GET /tasks/{key}` gives its option
  is refused as `invalid` there, such as `"dry_run": "y"`, a number as text, or a number
  outside the option's `minimum` and `maximum`, because the task would read it as another
  value. `V1TaskOptions` owns the checks for both.
- An option that holds libraries or connections, such as `library_ids` or `connection_ids`,
  names each by its key, as `GET /libraries` and `GET /connections` list it, in a preset and in
  a launch. A key nothing here has answers `unknown_value` at `/options/<name>/<n>`, and a
  number answers `invalid`, because a row number names nothing a caller can see. A job and a
  preset answer the keys, and `null` for a library or a connection removed since.
  `App\Web\Api\V1\Resources\OptionKeys` reads them both ways.
- A job a v1 write starts records the trigger source `external`, and `POST /api/v1/jobs`
  records the origin `external` whatever `triggerSource` it sends.
- A trigger created through the API has no token, because tokens stay out of the API. Its
  `hasToken` is false until Settings, Triggers binds one, and its hook refuses every call
  until then.

### Launching a task

`POST /api/v1/jobs` takes a JSON object naming either `taskKey` or an ordered `presetUids`
array, from `GET /api/v1/tasks?include=presets`. A handle or a name is not accepted, so a
stored script never depends on a name. A key no task has answers `400` `validation_failed` on
`/taskKey` with the code `unknown_value`.

A launch starts what Run Task and a trigger start, and the scan tasks, the set
`TaskDefinition::startsFromAnotherApp()` answers, and `GET /api/v1/tasks` lists only those. A task
Tabularr runs itself, such as Install Update, Empty Trash, or Change Media Location, answers `400`
`validation_failed` on `/taskKey`, or `/presetUids` for its preset, with the code `not_offered`.
So do Move to Trash and Restore File Version, whose own endpoints, `POST /files/{id}/trash` and
`POST /files/{id}/restore`, ask for `library:write`, and Delete Title. A retry of a run of such a
task answers `409` `conflict`, and so does a cancel, because a token that may not start a task may
not end its run partway either. A person stops such a run on the Tasks page. A trigger refuses the
same tasks when it is saved, and also refuses to be turned on for a task whose `triggerable` is not
`Yes`, such as Retime Subtitle Files, which `POST /api/v1/jobs` still starts. TASK_ENGINE.md
"Starting a task from a trigger" lists them.

```jsonc
{
  "taskKey": "5184af5c",          // Add Release Group Tags, or "presetUids": ["…", "…"]
  "targetPaths": ["/media/Series/Show/Season 01/ep.mkv"],  // or "runAll": true, never both
  "options": { "release_groups": ["-grp"], "skip_processed": false },  // the task's option keys
  "triggerSource": "servarr"      // optional label, defaults to "external"
}
```

- A launch names its scope one way. `targetPaths` runs the task on the files and folders it
  names, and `"runAll": true` runs it over its whole scope, every library under File List Source's
  Automatic walk. A call that sends both answers `400` `validation_failed` on `/runAll` with
  the code `conflict`.
- A task that takes the files it is given out of the library, Move to Trash or Delete Title, runs
  on the titles a call names and never over every library. Remove Release Leftover Files, which
  takes out only the leftovers it finds, runs over every library like any other task. `"runAll": true` for one answers `400`
  `validation_failed` on `/runAll` with the code `unsupported`, as a folder that holds a library
  is refused, and the message of a call that names nothing does not name `runAll`.
- A task that needs a target and gets neither answers `400` `validation_failed` on
  `/targetPaths` with the code `required`, and the message names `runAll`. Nothing is queued
  and no run is recorded. A task needs a target when `BatchTaskAdapter` runs it, which
  `TaskDefinition::needsTarget()` answers from the task's class, so every file task does. A
  task whose class runs itself finds its own work and launches with neither, such as Re-read
  Release Facts or Sync Title Tags. The scan family is the exception, because it declares
  `run_all`: a scan needs a target too, unless its preset sets `run_all` or its preset or
  `options` name libraries by key in `library_ids`, and otherwise it answers the same `400`.
  `App\Web\Api\LaunchScope` holds the rule for this endpoint and the script trigger.
- `options` never names `run_all` or `scan_gates`. Each answers `400` `validation_failed` at
  `/options/run_all` or `/options/scan_gates` with the code `unknown_field`, before anything
  is queued. The message for `run_all` says to send `"runAll": true`, and the one for
  `scan_gates` says to launch the scan task that runs the kind, because a caller chooses a
  scan's kind by choosing its task. A saved preset or a schedule that sets either still runs
  as it did. `GET /api/v1/tasks/{key}` leaves `run_all` out of a scan task's `options`.
- A `targetPaths` that names no file, such as an empty array, answers `400`
  `validation_failed` with the code `empty`, so an empty path placeholder never starts a run.
- `runAll` reaches the job as its `run_all` option, for a task that needs a target and for
  the scan family, which declares `run_all` itself. A retry of the run asks for the whole
  scope again. A title tag scope on a whole-scope run asks the tags across every library.
- Every answer that shows a job, the launch's, the job list's, a single job's, and a retry's,
  reports a whole-scope run as `"runAll": true` beside `targetPaths`, as the launch asked for
  it. A scan from a preset that sets `run_all` answers `runAll` too. The same answers report
  a scan's kind as `scanKind`, such as `scan` or `scan_and_update`, and null for a job that
  is not a scan. Two kinds run under Library Scan's task, so `scanKind` is what tells them
  apart. A scan whose launch named no kind, such as one from the Run Task panel, answers the
  kind its task runs. Neither `run_all` nor `scan_gates` appears in `options`, and both
  fields are read-only. A retry repeats the job's kind.
- A job answers the run it retries as `retryOfJobId` and the dry run it carries out as
  `dryRunJobId`, which Run for real sets, and each is null otherwise. A retry or a Run for
  real that folds into an identical job already queued names its run on that job, unless the
  job already names one. Either link turns null when history pruning removes the run it
  names. Both are read-only.
- Every path a launch names has to be inside a library root. A launch naming anything
  outside every configured root answers `400` `task_launch_failed` with the path in the
  detail, and one outside path refuses the whole launch. The check runs in
  `App\Tasks\Execution\TaskHandler`, where the browser, the API, and a trigger arrive. Import
  Files is the one task that says on its attribute that it reaches outside. The
  `tasks_outside_libraries` setting lets a launch reach outside, within the refusal list
  [SECURITY.md](SECURITY.md) "The desktop opener and task launches" describes.
- `triggerSource` is a label for filtering runs by the program that asked, of at most 64
  characters on one line, and no value gives a call any privilege it would not otherwise have. The run's origin is `external` whatever the
  label, so a call labeled `manual` or `cli` still walks the disk under File List Source's
  Automatic, never joins a person's or a schedule's queued run, and records no start row on
  the Events page.
- A job answers its `origin` beside `triggerSource`, and every place that says who started a
  run reads the origin. A label that differs follows it in parentheses, so a call labeled
  `manual` reads "API (manual)" in a chat notification's Started By and "Started
  automatically by the API (manual)" on the jobs page, never "You".
- `POST /api/v1/jobs/{id}/retry` records the origin and the label `external`, as a launch does,
  so an API retry never counts as a person's run. It keeps the File List Source the job named.
  A job no person, schedule, or CLI started walked the disk under Automatic, and the retry walks
  it again. A person's job on Automatic is walked too, as every API run is, which reaches every
  file the library lists. A retry in Tabularr keeps the origin `manual`, and Read Detailed
  MediaInfo and Run Again records `read_detailed_retry`, a person's run that reads the Detailed
  MediaInfo of each file before it acts.

#### Naming `targetPaths` says you have finished writing them

A launch with explicit `targetPaths` records that the caller has finished writing those
files, which is what a post-processing hook is by definition. Without it the run would
refuse to touch a file modified moments ago, defer it as possibly still being written, and
finish as `completed` with `1 skipped`, which for a hook that calls the instant it saves a
file is every run.

Two things bound it, so it is not a way to bypass the check:

- It applies only to the named paths, never to files discovered under a named directory, and
  never to a launch that names no paths at all.
- It is withdrawn automatically if the file is modified after the request was queued. A file
  still being written moves its modification time continuously, so it withdraws itself.

### Searching

`POST /api/v1/titles/search` and `/api/v1/files/search` take the conditions the Media Table's
filter builder stores. `anyOf` holds groups, each group's `allOf` holds conditions, and a file
matches when every condition of one group holds. A title matches when one of its live files
does. `filterPreset` runs a saved preset by its uid, and `anyOf` beside it is ANDed into each
of the preset's groups, as the Media Table's temporary filter is.

```jsonc
// POST /api/v1/files/search?sort=-sizeBytes&limit=100
{
  "filterPreset": "7d2e9b41c0a84f6e9d1b3a5c8e0f2d64",
  "anyOf": [
    { "allOf": [
      { "field": "audio.language_normalized", "operator": "eq", "values": ["JA"], "track": 1 },
      { "field": "file.file_size", "operator": "gt", "values": [20000000000] }
    ] }
  ]
}
```

- A key is the builder's `source.field`, and `x-condition-keys` in the spec lists every key
  with its value kind and operators. The keys are a public contract.
- A value is typed by its kind and in its field's base unit: bytes, seconds, bits per second,
  and RFC 3339 instants, never `4GB` or `1h30m`. A day, such as `2026-10-31`, a month, such as
  `2026-10`, and a year, such as `2026`, are whole in Tabularr's time zone, or in the zone they name,
  as in `2026-10-31 UTC`. A preset reads back with its days, months, and years as they are.
- A search refuses a condition of its body it cannot read. A key on a service with no connection
  answers `validation_failed` with the field code `unavailable`, and a preset's groups times the
  body's may not pass 64. A key of a provider's Details group, such as `themoviedb_details.keywords`,
  counts as one with no connection while every connection of the provider keeps Standard.
- A preset's condition on a service with no connection, or one that
  [cannot be read](FILTERS.md#a-rule-that-cannot-be-read), such as one with no value, matches nothing, as it does on the media
  page, and the preset's other groups apply. The answer then holds a `warnings` list beside `data`
  and `page`, on each page: a sentence for each such service, by the name Tabularr shows, and one for
  each such condition. A search with nothing to warn about carries no `warnings` key.
- A preset is refused as a whole at `/filterPreset` for a field comparison that is not valid or needs a
  connection, and a value the API has no form for.
- Paging, sort, and include stay in the query string, and the body holds only the conditions.
  A cursor carries a fingerprint of the merged conditions, so a cursor sent with another body
  answers `400`. A search offers no `includeTotal`, because a count evaluates the conditions
  over the library as a page does.
- `file.file_path` and `title.title_path` translate a caller's value under every operator, as
  a request path is translated.
- A file page sorted by `id`, the default, stops at its last match, so a broad search pages
  quickly. A title page, a file page under another sort, and a page of a rare match evaluate
  the conditions over the library once, from a few milliseconds to about a second. A script
  that walks every match sorts by `id`. A search page names no index, because a sort index
  walked for a rare match reads the whole library.
- `ConditionCatalog` publishes the keys from the Media Table's filter builder, and
  `ConditionKeysMatchTheSpecTest` holds `x-condition-keys` equal to it.

### Reading the running build

`GET /api/v1/system/status` answers the build and the caller:

```jsonc
{ "data": {
  "version": "0.1.0.1845-beta",   // the release, with the build number when known
  "build":   "1845",              // commits behind this build, or "dev"
  "commit":  "a0bfb83",           // the exact code
  "api":     { "version": "v1", "stability": "preview" },
  "time":    "2026-08-24T10:15:00Z",
  "caller":  { "type": "token", "name": "…", "scopes": ["system:read"] }
} }
```

`build` and `commit` are diagnostics to quote in a bug report. The update check compares
`version`, whose fourth segment is the build number, so a higher build of the same release is
newer, and nothing compares the `build` or `commit` fields themselves. Each comes from the stamp written at package time, else the `.commit-stamp` file
the tree carries, else `dev`. See [VERSIONING.md](VERSIONING.md#the-build-number).

The anonymous `/api/health` answers only whether Tabularr serves. It carries no version, build,
or commit, because an anonymous caller does not get to enumerate which build is running.

An uptime monitor reads its status code. It is 200 while Tabularr serves requests or runs a
database update, and 503 while Tabularr waits for a person, such as after a failed update or
when it cannot use its data folder. The body is the same either way, with `service` set to
`tabularr` and the reason in `status` and `storage`. `GET /api/v1/system/health`, with
`system:read`, lists the issues Settings, Status shows, and its `status` names the worst
problem. With no problem it is `not_checked` while a check could not read what it looks at, which
is listed with the severity `not_checked`, because nobody knows then that all is well, and `ok`
otherwise. A reminder, such as no password set, is listed with the severity `reminder` and leaves
the status `ok`, because it is no problem.

### The summary a dashboard reads

`GET /api/v1/system/summary`, with `system:read`, answers every number a dashboard tile
shows in one call: the library counts and size, the runs working and queued, the run that
finished last, whether a scan works and how far it has come, the outputs waiting in Staged
Files, the error and warning rows of the Events page in the last 24 hours, the health with
its count of problems, its count of reminders, and its count of checks that could not run, which
it keeps apart as the top bar does, and
what the last update check found. `SystemSummary` in the spec names
each field. `tasks.queued` leaves out a queued run that waits for a start time set on it, such as
a schedule's run that starts at midnight, until that time comes, as the top bar's task count does,
because that run is not supposed to run yet, and a run that waits behind another run is counted.

```jsonc
{ "data": {
  "library": { "libraries": 2, "titles": 25, "files": 100, "bytes": 608811614208,
               "titlesByKind": { "movie": 20, "series": 5, "album": 0 } },
  "tasks":   { "running": 0, "queued": 0, "failedUnreviewed": 0, "lastFinished": { … } },
  "scan":    { "running": false, "percent": null },
  "staged":  { "files": 0, "bytes": 0 },
  "events":  { "errors": 0, "warnings": 0, "since": "…" },
  "health":  { "status": "ok", "issues": 0, "reminders": 1, "notChecked": 0 },
  "update":  { "state": "up_to_date", "available": false, … }
} }
```

The answer has no per-field switch. A dashboard picks the values it shows, and each value
costs an index seek or a stored row. The file count and size come from
`cache_library_totals`, which `LibraryTotalsCache` recounts only after a file was added,
changed, or removed, because a live count over 138,000 files takes about 30 ms. Every other
read took under 3 ms in all against a copy of a 138,000-file library on 2026-11-12. The
update values read what the last check stored and never start a check.

## Hooks

A hook is a URL another app calls with its own payload. Its path never changes, and it sits
outside the versioned API for that reason.

### Firing a trigger at `/hooks/triggers/{uid}`

A trigger is a stored row that names its source app, the task it starts, that task's presets
and the API token allowed to fire it. The calling app holds only the trigger's URL and its
token, and the trigger's presets are the run's only options. Triggers are added, edited,
switched off, and deleted on Settings → Triggers. Its wizard saves the trigger and then shows
the URL, header, or command the calling program needs, and each row's Activity lists its newest receipts.
A row whose token is revoked, expired, deleted, or without `triggers:fire` says it needs a
token. The row reads the token's own state, because a request with a revoked, expired, or
deleted token answers `401` before the trigger is read and leaves no receipt.

A trigger's URL names its `uid`, 32 lowercase hex digits from `TriggerUid`, which never
changes. The wizard's URL ends with the trigger's name, such as
`/hooks/triggers/5be08c21d9f84a7a8e0f3c6d2b1a9e47/radarr-clean-subtitle-files`, so a person reading the
calling program's settings knows what the link is for. The name segment is lowercase letters and digits
joined by hyphens, at most 60 characters, and `TriggerHookPath` builds it as trigger-wizard.js
does. The route reads only the uid, so a renamed trigger's old URL keeps working.
`GET /api/v1/triggers` lists each trigger's `uid`, `hookMethod`, and `hookPath`.

A settings transfer keeps each trigger's uid, so the URL an app holds fires the same trigger on
the new installation. A trigger that arrives under another uid, because one of its name is
here or the file predates uids, is named in the import report with its old and new URL.
docs/SETTINGS.md "Groups" has the rules.

A trigger's URL named its row number until schema 237, which gave every trigger a uid and kept
its old path in `triggers.retired_hook_path`. A call to an old path fires nothing. With the
trigger's own token it answers `404` with `TriggerHookController::OLD_URL`, which says to copy
the URL again, and the trigger records a `rejected` receipt and an `old_url` refusal, so three
such calls raise `triggers.refused`. Any other token learns only that no trigger has that uid.
Settings, Triggers names the old path on the trigger's row until its Copy URL copies the new
one. `SetupTriggerUrlDuty` writes the new URL into each Sonarr, Radarr, or Lidarr whose webhook
Setup added and that still calls the old path, with a new token, when the background runner
starts and every half hour after, until that app answers.

| Source | Method | Credentials | What the request carries |
|---|---|---|---|
| `sonarr`, `radarr`, `lidarr` | `POST` | Basic with the username `token`, or Bearer | The native Webhook payload of Sonarr, Radarr, or Lidarr |
| `bazarr` | `GET` | Basic with the username `token`, or Bearer | Bazarr's own query, `path` and from 1.6.2 the file it wrote |
| `script` | `POST` | Bearer or Basic | `targetPaths` as one field, repeated form fields, or a JSON array, or `runAll` |

The media manager sources are the types `MediaManagerWebhookReaders` serves, in catalog
order. A connection module adds a source by listing a service implementing
`MediaManagerWebhookReader`, which supplies file paths and setup event names.

The request is checked in this order, and each refusal is answered before any work starts:

1. The token must authenticate and hold `triggers:fire`. A missing or bad token answers
   `401`, and a token without the scope answers `403`.
2. The uid must name a trigger. An unknown uid answers `404` `not_found`. An unauthenticated
   caller is answered the same whether the uid names a trigger, so it cannot map which exist.
3. The token must be the trigger's own token. Any other token answers `403`, so a leaked
   URL fires only its own trigger.
4. The method must be the source's method. The wrong one answers `405` with `Allow`.
5. A disabled trigger answers `200` with `ignored`, so the caller does not retry.
6. A trigger whose presets set an option its task refuses on a trigger, such as a track position
   as the only rule of Remove Audio Tracks or Skip Already Forced Files off for Add Blank Forced
   Subtitle Tracks, answers `200` with `ignored` and the sentence as its `reason`, starts nothing,
   and records a `webhook.rejected` event with the trigger's name and the sentence. `POST` and
   `PATCH /api/v1/triggers` refuse such a trigger with the same sentence. TASK_ENGINE.md
   "Starting a task from a trigger" has the rule.
7. A trigger whose task a trigger can no longer start, such as one that needs a person to look
   at each file, reads `enabled: false` from `GET /api/v1/triggers`, whatever its stored switch
   says, and a `PATCH` that would leave it on, by sending `enabled: true` or by giving an off
   trigger such a task without `enabled: false`, answers `400` `validation_failed` with the
   reason, as the Triggers page does. A `PATCH` that gives such a trigger a task a trigger may
   start leaves it `enabled: false` unless the patch says `enabled: true`.

A launch answers `{"data": {"jobId": 812, "status": "queued"}}`, with `startsInSeconds` when
the job waits before it may start. A request that launches nothing answers `200` with
`ignored` or `skipped` and the `reason`, and a refusal answers a problem.

What each source then does:

- A media manager's "Download" event, which covers import and upgrade, launches the task with
  Sonarr's `episodeFile.path`, Radarr's `movieFile.path`, or Lidarr's `trackFiles[].path`.
  Rename events use `renamedEpisodeFiles[].path`, `renamedMovieFiles[].path`, or
  `renamedTrackFiles[].path`. Lidarr's deleted files and previous paths never become task
  targets. A launch answers `202`.
- A Sonarr or Radarr upgrade also queues a system task, through `CleanUpAfterUpgradesLauncher`,
  that removes the recorded task outputs of the files the upgrade replaced, read from
  `deletedFiles`.
- A Sonarr file delete or a Radarr file delete whose `deleteReason` is `missingFromDisk` starts no
  task of the trigger's. For each title whose reported file is still on disk it queues [Ask
  Connections to Rescan](../site/content/manual/connection-tasks/ask-connections-to-rescan.md)
  after `SettingsRegistry::MEDIA_MANAGER_RELINK_SETTLE_SECONDS`, and a repeat for the title
  extends the waiting job. A title a run already waits for, because a file of it is in use, joins
  that run, as a library scan's request does, and its ID is the one `jobIds` names. A media
  manager that rescans a moved title from its old path reports every file missing while each one
  is on disk, and the rescan relinks them. With `tasks.default_check_file_use` on, the run has
  Skip Files in Use on, so a title a move is still copying waits until the copy settles, for up to
  12 hours. A file that is gone from disk was deleted, and its report answers `ignored`. The
  answer carries `jobIds` and, when one of those runs has a set start, `startsInSeconds`, the
  seconds until the soonest of them starts. A new rescan starts in the settle time, and a joined
  run starts when it looks again, which is the `not_before` it waits in the queue with, so a run
  that waits for a copy to settle can answer many minutes. A joined run that holds no set time,
  because it is running or waits only for a free worker, adds nothing to the field, and an answer
  that names only such runs leaves `startsInSeconds` out.
- The media manager's Test button validates the trigger's task and presets without launching
  work. A valid selection answers `200`, and a missing task or invalid preset answers `400`.
- A media manager payload that names no file path is a benign `200` with `ignored`, because
  a non-2xx makes the media manager retry and mark its connection failed.
- A Bazarr request is described in its own section below.
- A script request launches the task on its `targetPaths` and answers `202`. One path may
  arrive as a single field. A request with `runAll` true runs the task over its whole scope.
  A JSON body sends it as `true` or `false`, as `POST /api/v1/jobs` does, and any other JSON
  value answers `400` with the code `invalid`. A form field reading `true` or `1` is true, and
  `false`, `0`, or an empty field read as false. The scope rules are the ones `POST /api/v1/jobs` follows above: a task that
  needs a target and gets neither answers `400` with the field `targetPaths` and the code
  `required`, both answer `400` with the field `runAll` and the code `conflict`, and a
  `targetPaths` that names no file answers `400` with the code `empty`. The trigger's presets
  are its options, so a request's `options` are not read, and one that names `run_all` or
  `scan_gates` answers `400` with the field `options.run_all` or `options.scan_gates` and
  the code `unknown_field`, as `POST /api/v1/jobs` refuses it. Each refusal comes before
  anything is queued and records a rejection.
- A trigger's run reads its folders from the disk, because File List Source's Automatic walks for
  every run a person, a schedule, or the CLI did not start. A file a scan has not read yet is
  found. A trigger's preset may set `file_source` to `database` to list the folders from the
  library instead. Named files are always read from disk. [SEARCH_MODE.md "File List Source"](SEARCH_MODE.md#file-list-source)
  has the table.
- A path that is a placeholder in double braces, such as `{{subtitles}}` in one pair of quotes
  or none, answers `400` with the field code `placeholder` before any path check, from a
  script or from Bazarr. Its sender left the placeholder in place, and the library check would
  report it as a path no library holds. The name inside the braces is one line of at most 64
  characters, because the refusal writes it to the log, and the problem names the field that
  carried it. `CallerPathTranslator::unreplacedPlaceholder()` owns the rule.
- A soft refusal, such as the same task already running for that path, answers `200` with
  `skipped` on every source. A hard failure answers `400` `task_launch_failed`, and its
  receipt and Events row carry the launch's own reason, such as a path outside every library.

There is no URL override. A run that must keep its filenames uses a preset that says so,
and no query key changes how a task runs.

```
# Sonarr → Settings → Connect → Webhook, method POST:
URL:      http://<your-app-host>/hooks/triggers/5be08c21d9f84a7a8e0f3c6d2b1a9e47
Username: token
Password: tbr_xxxx
# Or the same URL with this header:
Authorization: Bearer tbr_xxxx
```

In Sonarr and Radarr, enable On File Import and On File Upgrade under Settings → Connect, and
On Episode File Delete or On Movie File Delete for the missing-file rescan, which is optional.
`MediaManagerWebhookReader::eventNames()` and `missingFileEventName()` name them, and the
wizard shows them. In Lidarr, enable On Release Import and On Upgrade. A trigger whose task is
a library scan also takes On Rename, which `renameEventName()` names, so the scan finds a
renamed file under its new name. Any other trigger records a Rename event as ignored, with a
reason that says to uncheck it, and launches nothing, because a rename moves a file the
library already holds.
Import and upgrade both send a Download event, told apart by `isUpgrade`. ImportFailure
and unrelated Lidarr events carry no accepted paths and answer the no-op response.
The source contract and synthetic event fixtures are documented in
[the Lidarr webhook fixtures](../tests/Fixtures/Webhooks/Lidarr/README.md).

#### Each trigger keeps its receipts

Every request that resolves to a trigger writes one receipt to `runtime.trigger_receipts`:
the time, the event the caller named, the number of paths, the outcome, and the job ID when a
job was queued. The outcomes are `queued`, `skipped`, `ignored`, `test`, and `rejected`, and
the last four carry a reason. The Triggers page labels `queued` Accepted, whether the run
starts at once or after a wait. A refused launch's reason is the launch's own, in its words.
The newest 200 receipts per trigger are kept, pruned on each insert, and deleting a trigger
deletes its receipts.

A request to a trigger's URL that the token check refuses with `401` writes no receipt,
because it never reached the trigger. It replaces the trigger's one row in
`runtime.trigger_refusals` instead: the time and the reason, such as a missing token or one
that is invalid, revoked, or expired. One row per trigger keeps a caller with no token from
pushing the receipts out. Last Request and Activity list the refusal among the receipts as
`rejected`, so a sender holding a deleted token shows on the Triggers page. A throttled
request answers `429` and writes nothing, so the throttle costs no database work.

Three refused calls of the trigger's own app, an hour or more apart with none accepted between
them, raise the health issue `triggers.refused`, which `GET /api/v1/system/health` and a Health
Alert notification carry. It names each such trigger, and the next accepted call clears it.
[HEALTH.md "Refused triggers"](HEALTH.md#refused-triggers) says which refused calls count.

An accepted request adds no Events row. A rejected one adds one coalescing `WebhookRejected`
row naming the trigger and the reason. The launch's own refusal logs at notice, so it adds no
second row. A request that resolves to no trigger, such as an unknown ID, has no
trigger to hold a receipt and appears on Events only.


### Setup's address check at `/hooks/check`

`POST /hooks/check` answers the test message Setup's Automation step asks Sonarr, Radarr, or
Lidarr to send, before any token or trigger exists, and starts nothing. The request carries a
check code where a trigger's request carries its token, as Basic credentials with the username
`token` or as Bearer. The code is an expiry, a nonce, and an HMAC of both under a key in the
runtime directory, and it is accepted for five minutes. A valid code answers `200` with
`{"data": {"event": "test"}}` and leaves a receipt for the code, a file named after its expiry and
nonce in `address-check-receipts` beside the key, and anything else answers `401`. Sonarr, Radarr,
and Lidarr pass a test whenever the address answers with a success, which a server that answers
every request does as well, so `AppReachCheck` counts a passed test as reaching this install only
when it finds the receipt, which it then removes. The code fires no trigger and reads no data.
Bazarr sends no test message, so before Tabularr writes Bazarr's webhook it posts a code to this
route at the address itself, as Bearer, and writes the webhook only when it finds the receipt.

### Calls that arrive while Tabularr can take none

Tabularr takes no call for the moment while [Optimize Databases](../site/content/manual/system-tasks/optimize-databases.md)
compacts a database, which can take minutes, and while a Linux package replaces the program, which
takes seconds. `App\Web\Api\HeldCalls\HeldCallGate` answers for it, before the token is read.

- A call of a trigger is kept as it arrived in `runtime/held-calls`, a file each that only the
  service account can read, and answered `200` with `{"data": {"held": true, …}}`, because Sonarr,
  Radarr, Lidarr, and Bazarr send a webhook once. `HeldCallsDuty`, the background runner's first
  duty, takes each one up afterwards, the oldest first, with the address and the token it came with,
  so the token is checked, the receipt is written, and the run starts then. A call that ends in an
  error is tried three times. A compaction can fill a small disk for some seconds, so the duty keeps a
  file of 2 MB beside the calls, `room`, which gives way to a call that finds the disk full. At most `HELD_CALLS_MAX` calls and `HELD_CALLS_MAX_BYTES` bytes are
  kept, and a call past either is answered `503` with `Retry-After`.
- A request of `/api/v1` that changes something goes on while the database it writes to takes writes.
  Otherwise it waits for the
  compaction only during its first `WEB_COMPACTION_WAIT_SECONDS`, so one of a small database goes
  unnoticed, and is then answered `503` `unavailable` with `Retry-After` at once, because a
  request that waited longer would hold a web worker and every page behind it. Its `detail` says that
  Tabularr is compacting its database and that nothing was saved or started. Reads and searches
  go on. A save on a page is answered the same way, see
  [DATABASE.md](DATABASE.md#while-a-database-is-compacted).
- `POST /jobs/{id}/cancel` of Optimize Databases itself always ends its run. For another task's run the
  cancel cannot be stored while the database takes no writes, so the `detail` says that the task goes on and
  to cancel it again later.

### Bazarr external webhook

Bazarr 1.5.4 and later can call an external webhook after it writes or deletes a subtitle. It is
the one way Tabularr offers to set Bazarr up, on every system. An older release has none.
In Bazarr 1.6.1 and later, open Settings → Application → General → Incoming Webhooks.
In 1.5.4 to 1.6.0 it is Settings → General → External Integrations.
Configure the URL of a `bazarr` trigger:

```text
http://<your-app-host>/hooks/triggers/5be08c21d9f84a7a8e0f3c6d2b1a9e47
```

Do not add a query string. Bazarr appends its own. Set the Basic-auth username to `token` and
the password to the trigger's own token, which holds `triggers:fire`. Bearer authentication
remains available for manual clients.

Bazarr 1.6.2 and later send `path`, the media file's folder, with `action_type`,
`subtitle_path`, `media_path`, `language`, and `media_type`. Earlier releases send `path`
alone. The parameters arrived in 1.6.2-beta.0, from
[`bazarr/utilities/autopulse_webhook.py`](https://github.com/morpheus65535/bazarr/blob/v1.6.2/bazarr/utilities/autopulse_webhook.py).

- An `action_type` of `delete` launches nothing. It answers 200 with `ignored` and records an
  `ignored` receipt. Bazarr 1.5.4 to 1.6.1 also call after a deletion, and their request
  cannot be told from a download, so it runs the task on the folder.
- A request naming `subtitle_path` and `media_path` runs the task at once on one file, with a
  writer handover, because Bazarr calls after it has finished both. The file is the subtitle
  when the task's resolved `include_extensions` names its extension, and the video otherwise. A
  subtitle task such as [Clean Subtitle Files](../site/content/manual/subtitle-tasks/clean-subtitle-files.md) reads the new subtitle, and a container task such
  as [Clean Embedded Subtitles](../site/content/manual/subtitle-tasks/clean-embedded-subtitles.md) reads the video beside it. The list resolves through the
  trigger's preset, the task's own default, and the master default, as a run does.
- A request naming the subtitle reports it to the New Subtitles page before the launch,
  whatever task the trigger runs. A subtitle at a new path is registered first, because a
  task that runs on the video never registers it, and a subtitle Bazarr wrote over a file
  Tabularr holds, as an upgrade does, keeps its row.
- A request naming `path` alone, or naming a file that is not on disk, runs the task on the
  folder after the settle wait below. When that task is a Library Scan, the scan lists the
  subtitles it finds new with the Bazarr source, so the New Subtitles page says they came from
  Bazarr and reads their provider and score.
- Every path is translated through the token and global path mappings, and the job carries
  the trigger source `bazarr`. The receipt's event is the `action_type`.
- A request without `path` is an older Bazarr's connection test. It answers 200, records a
  `test` receipt, and launches nothing.
- Accepted work and soft skips answer 200, because Bazarr treats only 200 as success.

#### Bazarr's Test button

Bazarr tests a webhook URL containing `/triggers/` by requesting `<base>/stats` with the same
credentials, so a trigger's URL is tested at `/hooks/stats`. That endpoint authenticates
with `triggers:fire`. It answers 200 when the token fires at least one trigger and records a
`test` receipt on each, and it answers `404` with an Events row when the token fires none.
It launches nothing.

Set up order matters. Save the webhook URL and the credentials in Bazarr first, then press
Test. Bazarr's test reads its saved configuration
([`bazarr/api/system/settings.py`](https://github.com/morpheus65535/bazarr/blob/master/bazarr/api/system/settings.py)),
so a first-time setup that tests before saving tests an empty configuration, and an edited
one tests the previous values.

#### A named file needs no wait

The run on `subtitle_path` or `media_path` declares a writer handover for that one file, as a
Sonarr import does. Tabularr looks at the file once before it records the launch. Where Tabularr
and Bazarr are separate NFS clients of a server that grants write delegations, that first look
sets the file's modification time, and it must fall before the launch for the handover to
hold. A later write by anything else still withdraws the handover.

#### A folder waits to settle

A folder cannot certify the files under it, so a launch on `path` records no writer handover,
and the subtitle Bazarr has just written is zero seconds old.
`MtimeRecencyProbe` reads an unaccounted-for write inside
`SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS` as a live writer, a subtitle is not a media
container so the completeness inspector abstains, and a run starting at once therefore
skips the one file the notification was about and finishes `1 skipped`.

The endpoint queues the job with `jobs.not_before` set to
`SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS` from now, and no drain may claim it
before then. The scheduling duty drains the queue each tick, so the run starts within one
tick of falling due. The wait is a column on the row, so it survives a restart of the web
tier, the worker, and the background runner.

- The response still returns at once, carrying `startsInSeconds`.
- A repeat for the same folder extends the waiting job rather than queueing a second one,
  through the exact-duplicate collapse in `TaskHandler::launch()`, and the extension is
  capped at `SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_CAP_SECONDS` past the moment the
  job was queued. A burst of subtitle downloads in one folder is one run. A repeat the cap
  leaves no time to settle queues its own job, and the repeats after it extend that one.
- A file that is still being written when the run starts is still deferred. The wait buys
  time for a finished write and vouches for nothing.
- A queued job that nobody delayed is not adopted. The trigger queues its own job, because
  a job that may start now would reach the fresh subtitle too early.
- On an NFS server that grants write delegations, the run's own first look makes the
  subtitle fresh again, and the run skips it. A Bazarr release that names the file avoids
  this.

### Commands a source runs

The wizard's Custom Command saves a `script` trigger and builds a one-line command that posts one
path to that trigger's URL, so the task runs on that file with no wait.

| Format | Where it goes | What it is |
|---|---|---|
| Linux or macOS | The source's command field, or a script | `sh` with `curl`, reading the path from the environment variable |
| Windows | The source's command field, or a script | `powershell.exe` with `Invoke-RestMethod`, reading the path from the environment variable |
| PowerShell Prompt | A PowerShell window | `Invoke-RestMethod`, which asks for the path, for checking a token and a task by hand |

The command's text is the same for every path and holds no placeholder. The path is read when the
command runs, so it is data whatever characters it holds. The text reads the same in `sh`, `bash`,
`zsh`, `ksh`, `fish`, and `tcsh`, in `cmd.exe` and PowerShell, and started with no shell.
`isPathVariable()` in `app/trigger-wizard` accepts the variable's name.
`tests/js/trigger-wizard-command.test.js` runs each format against a loopback receiver and reads
back the method, the `Authorization` header, the trigger URL, and the decoded path.

```sh
sh -c 'curl -fsS -X POST "http://127.0.0.1:7676/hooks/triggers/5be08c21d9f84a7a8e0f3c6d2b1a9e47" -H "Authorization: Bearer tbr_xxxx" --data-urlencode "targetPaths[]=$TABULARR_PATH"'
```

The source sets the variable. One that hands a path to a script as an argument is served by a
script that sets the variable from the argument and then runs the command unchanged:

```sh
#!/bin/sh
export TABULARR_PATH="$1"
```

A source that does neither sends the trigger's request itself, as a Custom Webhook. The same shapes
serve a cron job or a Tautulli script. Point either at `POST /api/v1/jobs` with a `tasks:run` token
to choose the task in the call.

A path is read as it was sent, a space at its end included. Only space before it and a line break
after it are dropped. Paths belong in the body, because a query string is written to the access logs. A `targetPaths`
that names no file is refused, so a variable that is not set starts nothing, and a script that
should run the task over its whole scope leaves the field out and sends `runAll=true` instead.

The call returns `202` as soon as the job is queued, so the source is never held waiting for the
task to finish.

### Outgoing notifications

Tabularr also calls other apps. A Webhook target on Settings → Notifications receives each
event it subscribes to as a `POST` of one JSON envelope, and a Script target reads the same
envelope on standard input. The `webhooks` section of `api/openapi.yaml` describes the envelope
and every type, and [NOTIFICATIONS.md](NOTIFICATIONS.md) the sending side.

| Field | Holds |
|---|---|
| `id` | The event's ULID, the same for every target it reaches |
| `type` | `task.finished`, `task.failed`, `file.changed`, `title.added`, `scan.finished`, `health.alert`, `episode.mismatch`, `update.available`, or `test` |
| `apiVersion` | `v1`, whose resource shapes `data` carries |
| `occurredAt` | When the event happened, RFC 3339 in UTC |
| `message` | One sentence for a person, never empty |
| `app` | `name` and `version` of the install that sent it |
| `data` | The type's own fields: a job as `GET /jobs/{id}` answers it, the files a change produced, a title, a scan's counts, a health issue, or a release |

The payloads follow this document's conventions. Paths are in the receiver's view, through the
Path Translation table and then the target's own path rules, in the order and shape of a
token's. A Script target reads the server's paths. A receiver ignores a field or a type it does
not know, because v1 adds both without a version change.

Each request is signed by the Standard Webhooks layout with the target's `whsec_` secret.

| Header | Holds |
|---|---|
| `webhook-id` | The delivery's own `msg_` ID, kept across retries and never the database row ID |
| `webhook-timestamp` | When this attempt was sent, in Unix seconds |
| `webhook-signature` | `v1,` and the base64 HMAC-SHA256 of `id.timestamp.body`, keyed with the bytes after `whsec_` |

The answer decides what happens next. Any `2xx` delivers the event. A `4xx` other than `408`,
`425`, and `429` fails it at once. Anything else, or no answer within 15 seconds, is tried again
after 1 minute, 5 minutes, 30 minutes, 2 hours, and 6 hours, and a `429` or `503` with
`Retry-After` waits as long as it says, up to an hour. Each target receives its events in
order, one at a time, and a receiver that drops a repeated `webhook-id` never acts twice on a
retry whose answer was lost.

## Example: Sonarr/Radarr Connect

A minimal Connect "Custom Script". It sends the imported file to Add Release Group Tags. Radarr
sets `radarr_moviefile_path` in place of `sonarr_episodefile_path`.

```sh
jq -nc --arg path "$sonarr_episodefile_path" \
  '{taskKey: "5184af5c", targetPaths: [$path], triggerSource: "servarr"}' |
  curl -fsS -X POST "$TABULARR_URL/api/v1/jobs" \
    -H "Authorization: Bearer $TABULARR_API_TOKEN" \
    -H "Content-Type: application/json" \
    -d @-
```

## Architecture notes

- A v1 request is resolved into one `App\Web\Api\V1\V1Caller` by `V1Auth`, which calls
  `App\Web\Api\ApiAuthGuard` for a token, then `App\Auth\ApiTokenService`, then
  `App\Auth\ApiTokenRepository`, which owns the `api_tokens` table.
- The `/api/v1` controllers live in `App\Web\Api\V1\Controllers` and answer only through
  `V1Responder`, which `V1ControllerMustUseV1ResponderRule` enforces. Their routes are
  registered in `App\Web\Api\V1\V1Routes` and `V1LibraryRoutes`. `App\Web\Api\V1\Resources`
  holds the one producer of each resource's JSON shape. The hooks are
  `App\Web\Controllers\TriggerHookController`, registered in `App\Web\Routing\HookRoutes`.
- `App\Web\Api\V1\Http` holds the responder, the problem details, and the request parsers:
  `PageRequest`, `Cursor`, `Page`, `SortSpec`, `IncludeSpec`, `CollectionRequest`,
  `QueryParameters`, `JsonBody`, `BodyFields`, and `MergePatch`. `PageRequest::DEFAULT_LIMIT`
  and `MAX_LIMIT` are part of the published contract rather than settings.
- `App\Web\Api\V1\Queries` holds the keyset reads, because the UI's readers return screen
  shapes. Controllers hold no SQL. `KeysetOrder` builds a sort's order and seek with the row
  ID as the last term. A live file page names its sort's partial index with `INDEXED BY`,
  because SQLite's statistics otherwise lead it to sort every live row for each page.
  `KeysetQuery::fetchPage()` picks a page's IDs from the base table first and joins the wide
  columns to that page alone.
- `App\Web\Api\V1\Search` reads a search body into the media table's filter rules, and runs
  them through the media table's own match query.
- Triggers are read through `App\Tasks\Triggers\TriggerRepository`, which owns the
  `triggers` and `trigger_task_presets` tables. Receipts are written through
  `App\Tasks\Triggers\TriggerReceiptRepository`, which owns `runtime.trigger_receipts` and
  `runtime.trigger_refusals`.
- `App\Web\Api\V1\Idempotency\IdempotentRequests` runs each write that takes an
  `Idempotency-Key`, and `IdempotencyStore` owns `runtime.api_idempotency_keys`.
- `App\Web\Security\ApiCors` answers a preflight and stamps the CORS headers on every answer
  under `/api/v1/`, and `WebKernel` calls it on every request.
- The kernel answers problem details for a path under `/api/v1/` or `/hooks/` that no route
  serves, `404` `not_found`, and for a path called with a method it does not take, `405`
  `method_not_allowed` with `Allow` from `Router::allowedMethods()`. An exception that escapes
  a v1 or hook controller answers `500` `internal_error` with the request ID.
- `Response::send()` sets the status after the headers. PHP turns a status other than `201`
  or a redirect into `302` when `Location` is written, so the other order would answer every
  `202` launch as `302 Found`. `ResponseThroughServerTest` sends `202`, `201`, and `303`
  through a real server.
- Every launch, cancel, and retry is delegated to
  `App\Tasks\Execution\TaskLifecycleService`, the single source of truth shared with the web
  UI's `TasksController`, so the two entry points cannot drift.
- Every other write calls the service its button in the UI calls. A scan goes through
  `App\Web\Services\LibraryScanService`, a trash through `FileTrashLauncher`, a restore
  through `App\Tasks\System\FileRestoreLauncher`, a preset through
  `App\Tasks\Execution\TaskPresetEditor`, a trigger through `TriggerRepository`, and a tag
  through the `App\Library\TitleTags` services the tag editor uses.
- `WorkerActivity::countsAsActivity()` leaves `/api/v1/`, `/hooks/`, and `/api/health` off the
  idle clock. A script's or a webhook's work runs in task subprocesses, so it does not hold
  the web worker's memory.
- `CallerPathTranslator` owns both directions of path translation for the jobs endpoint, the
  reads, and the hooks.

## The spec

`api/openapi.yaml` is the contract, written by hand before the code it describes. Generating
it from PHP attributes would describe what the code does rather than what it promised.
`php tools/openapi-build.php` writes the `api/openapi.json` Tabularr serves, and `--check`
fails when the two differ. The packages ship `api/`, because the spec route reads the JSON
from the program root, and `ApiDescriptionShipsTest` holds the `.deb`, the Windows installer,
and the image to it.

| Test | What it holds |
|---|---|
| `OpenApiRouteInventoryTest` | Every v1 route is an operation of the spec, every operation has a route, and no route sits under `/api/` outside `/api/v1/` and `/api/health` |
| `UnknownFieldsTest` | Every operation refuses an unknown query parameter, an unknown field at every depth of its body, and a body it does not take |
| Each endpoint test, through `OpenApiResponseValidator` | A real answer, refusals included, matches its operation's schema |
| `OpenApiDocumentTest` | The spec's error codes are the `ErrorCode` enum, and every gated operation lists `400` |
| `ConditionKeysMatchTheSpecTest` | `x-condition-keys` is the filter builder's catalog |
| `NotificationCatalogMatchesTheSpecTest` | The `webhooks` entries are the notification event types, each with an example only its own schema accepts |
| `NotificationFlushTest` | A real delivery of every notification type matches its entry under `webhooks` |
| `NotificationRaiseSitesTest` | Each place Tabularr raises a notification leaves a delivery that matches its entry under `webhooks` |

A route reaches the router through `RouteTable::register()` and through the controllers
`WebKernel` passes it. The endpoint tests build the routes by reflection and miss the kernel,
so a new controller also needs one request through the real kernel, as
`V1KernelCredentialsTest` and `V1KernelCorsTest` send.

## What the API leaves out

| Left out | Why |
|---|---|
| Settings, tokens, backups, power controls, and streaming | A token that could mint tokens or change security settings would escalate itself, and the rest are shaped around screens |
| Real-time events for API clients | The UI's Mercure hub serves the browser's own session |
| Rate limits per token and address allowlists | The failed-token throttle covers the case that matters |
| JSON:API | Its compound documents and relationship objects cost every client more than `include` does |
| GraphQL | A single-user media app has no need to batch arbitrary queries, and caching, scopes, and path translation are harder over one endpoint |
| Offset paging | An offset scan grows with the library, and a cursor seek does not |
| `PUT` | Every update is partial |
| ETags and `If-Match` | One user editing one title from two tools at once is too rare to carry their cost. They can arrive later without a version change |
