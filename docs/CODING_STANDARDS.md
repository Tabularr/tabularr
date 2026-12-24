---
covers:
  - phpstan.neon
  - tests/PHPStan/Rules
  - .php-cs-fixer.dist.php
  - tools/eslint-rules
  - web/assets/js/app/css-named-colors.js
  - web/assets/htmx
---

# Coding standards

This document holds the engineering standards, which are the rules a human teammate follows
too. The behavioral rules for an AI agent live in [`AGENTS.md`](../AGENTS.md), which Claude Code
loads through [`CLAUDE.md`](../CLAUDE.md).

Every rule here is binding, and most are machine-enforced. The Enforced line names the
PHPStan rules or tests, and their mechanics, allowlists, and edge cases are documented on the
rule and test classes themselves (`tests/PHPStan/Rules/*.php`) rather than repeated here. A
section links a topic doc for depth and history. Section headings are stable anchors that
code comments and other documents reference by name, so a heading changes only together with
every reference to it, in one commit.
`TopicDocReferencesTest` fails the build on a reference to a heading of any topic doc that
does not exist, and `NoPlanReferencesTest` on a public file that names a plan or a record.

Read this header, then the sections the table below names for what your change touches.

| A change that touches | Reads |
|---|---|
| Any code | [Follow the Happy Path](#follow-the-happy-path), [Result Class](#result-class-no-exceptions), [Prose — comments, docblocks and docs](#prose--comments-docblocks-and-docs) |
| The schema or a table | [Schema changes](#schema-changes), [SQL & Database Handling](#sql--database-handling), [Schema naming](#schema-naming), [Media identity](#media-identity-is-durable--never-auto-delete-it) |
| A repository or a query | [SQL & Database Handling](#sql--database-handling), [Database row models](#database-row-models--final-readonly--fromrow), [Speed checks](#speed-checks), [Casting `mixed` Values](#casting-mixed-values-phpstan) |
| A setting | [Settings storage](#settings-storage--one-owner-per-key), ["Automatic" settings](#automatic-settings--the-app-sizes-it-for-this-machine), [Caching](#caching--cross-worker-invalidation-appcorecache) |
| A task | [Work that needs a connection](#work-that-needs-a-connection), [Task options](#task-options--three-tiers-one-owner), [Task identity](#task-identity), [ProcessOutcome](#processoutcome--one-resolution--orthogonal-effects), [File reports](#file-reports--every-result-says-what-happened-to-the-file), [Skip reasons](#skip-reasons--declared-on-the-task), [Output-file identity](#output-file-identity--install-through-fileinstaller-never-declare-a-replacement), [Scheduling](#scheduling--the-scheduler-enqueues-it-never-executes) |
| The scan | [A library scan fills what it finds](#a-library-scan-fills-what-it-finds--refreshes-belong-to-scan--update), [Media identity](#media-identity-is-durable--never-auto-delete-it) |
| A file on disk | [Moving a media file](#moving-a-media-file--filetransfer-owns-every-byte), [A file's extension](#a-files-extension--fileextension-owns-every-read), [Reading a subtitle track inside a video](#reading-a-subtitle-track-inside-a-video--embeddedsubtitlereader-owns-every-read), [Paths](#paths--pathnormalizer-is-the-single-normalizer) |
| A view, a partial, or JS | [Frontend](#frontend-htmx-and-mercure-first), [Tabularr draws its own menus](#tabularr-draws-its-own-menus), [The page stays where the person left it](#the-page-stays-where-the-person-left-it), [A native title](#a-native-title-is-only-for-a-clipped-value-set-through-one-helper), [Prose — text the user reads](#prose--text-the-user-reads), [A confirm that destroys data](#a-confirm-that-destroys-data), [Displaying dates & times](#displaying-dates--times--dateformatter-is-the-single-authority), [Mercure](#mercure-real-time-push) |
| A controller or the API | [HTMX/API Error Responses](#htmxapi-error-responses-must-be-logged), [The page stays where the person left it](#the-page-stays-where-the-person-left-it), [Expensive reads](#expensive-reads), [External triggers](#external-triggers-use-the-http-api--never-a-cross-user-cli-shell-out), [The public API](#the-public-api--apiv1-is-a-contract) |
| A spawned process or a platform branch | [Commands are argv lists](#commands-are-argv-lists--never-escapeshellarg), [The process environment](#the-process-environment), [The host platform](#the-host-platform) |
| A long-lived service | [Caching](#caching--cross-worker-invalidation-appcorecache), [Dependency Injection](#dependency-injection-php-di), [Layers](#layers), [Logging](#logging), [Time measurement](#time-measurement) |
| A test | [Testing](#testing) |
| Behavior a website page or a topic doc covers | [Docs that follow the code](#docs-that-follow-the-code--covers-and-toolsdocs-affectedphp) |

These rules hold for every change.

- LF line endings, which `.gitattributes` holds. A checkout with CRLF endings breaks the
  shebang line of every shell script.
- Type hints on every parameter, return type, and property, and `declare(strict_types=1)` at
  the top of every PHP file, so a value of the wrong type fails at the call instead of being
  converted.
- Class, interface, trait, and enum constants declare the narrowest type their value has.
  Enforced: `ClassConstantMustDeclareTypeRule`. Global constants have no type declaration.
- A docblock says what the signature does not, such as a guarantee, a unit, a failure, or a
  side effect. A docblock that repeats the signature is deleted, and
  [Prose — comments, docblocks and docs](#prose--comments-docblocks-and-docs) says how one
  reads.
- No full-stack framework. The app is a long-lived worker over SQLite alone, wired by an
  explicit container, and each need a framework would bundle takes a single library instead,
  such as PHP-DI for the container and htmx for partial swaps.
- Output goes through an injected `App\Core\Logging\LoggerInterface`, never through `echo`,
  `print`, or `var_dump`. Enforced: `NoEchoForLoggingRule`. See [Logging](#logging).
- Best-effort side work, such as a cache write, a Mercure publish, or a queue-file write,
  never throws and never interrupts the main task. It is wrapped and logged.
- A parameter that carries a credential, such as a password, an API key, a JWT, or a bearer
  token, takes `#[\SensitiveParameter]`, so the value never appears in a stack trace.
  Enforced: `SensitiveParameterMustBeAttributedRule`. See
  [Secrets](#secrets--sensitiveparameter).

## Contents

- [Backward compatibility](#backward-compatibility)
  - [No backward-compatibility code inside Tabularr](#no-backward-compatibility-code-inside-tabularr)
  - [Public contracts and their deprecation period](#public-contracts-and-their-deprecation-period)
- [Schema changes](#schema-changes)
  - [Template fixes are file changes](#template-fixes-are-file-changes)
- [Follow the Happy Path](#follow-the-happy-path)
- [Result Class (No Exceptions)](#result-class-no-exceptions)
- [Casting `mixed` Values (PHPStan)](#casting-mixed-values-phpstan)
- [SQL & Database Handling](#sql--database-handling)
  - [Schema naming](#schema-naming)
  - [Database row models — `final readonly` + `fromRow()`](#database-row-models--final-readonly--fromrow)
  - [Speed checks](#speed-checks)
- [Paths — `PathNormalizer` is the single normalizer](#paths--pathnormalizer-is-the-single-normalizer)
  - [A NUL byte is refused where a path comes in](#a-nul-byte-is-refused-where-a-path-comes-in)
- [Media identity is durable — never auto-delete it](#media-identity-is-durable--never-auto-delete-it)
- [A library scan fills what it finds — refreshes belong to Scan & Update](#a-library-scan-fills-what-it-finds--refreshes-belong-to-scan--update)
- [Dependency Injection (PHP-DI)](#dependency-injection-php-di)
- [Frontend: HTMX and Mercure first](#frontend-htmx-and-mercure-first)
  - [JavaScript structure (when you must write JS)](#javascript-structure-when-you-must-write-js)
  - [The browser floor](#the-browser-floor)
- [Tabularr draws its own menus](#tabularr-draws-its-own-menus)
- [The page stays where the person left it](#the-page-stays-where-the-person-left-it)
- [Displaying dates & times — `DateFormatter` is the single authority](#displaying-dates--times--dateformatter-is-the-single-authority)
- [Displaying spans of time — `DurationFormatter` is the single authority](#displaying-spans-of-time--durationformatter-is-the-single-authority)
- [File types a feature takes — `VideoContainers` and `SubtitleFormat`](#file-types-a-feature-takes--videocontainers-and-subtitleformat)
- [Episode codes — `EpisodeCode` is the single authority](#episode-codes--episodecode-is-the-single-authority)
- [Displaying sizes — `ByteFormatter` is the single authority](#displaying-sizes--byteformatter-is-the-single-authority)
- [Video resolutions — `VideoResolution` is the single authority](#video-resolutions--videoresolution-is-the-single-authority)
- [Connections in use — `ConnectionInUseSql` is the single authority](#connections-in-use--connectioninusesql-is-the-single-authority)
- [Work that needs a connection](#work-that-needs-a-connection)
- [Requests to media servers stay on one title](#requests-to-media-servers-stay-on-one-title)
- [Title artwork addresses](#title-artwork-addresses)
- [A title's year, date, and IDs — `ShownTitleIdentity` is the single authority](#a-titles-year-date-and-ids--showntitleidentity-is-the-single-authority)
- [Displaying counts](#displaying-counts)
- [Mercure (Real-Time Push)](#mercure-real-time-push)
- [HTMX/API Error Responses Must Be Logged](#htmxapi-error-responses-must-be-logged)
- [Expensive reads](#expensive-reads)
- [Naming & Structure](#naming--structure)
  - [Folder boundaries](#folder-boundaries)
  - [Layers](#layers)
- [Code style — PER Coding Style 3.0](#code-style--per-coding-style-30)
- [Spelling — American, identifiers, and prose](#spelling--american-identifiers-and-prose)
- [Prose — comments, docblocks and docs](#prose--comments-docblocks-and-docs)
- [Prose — text the user reads](#prose--text-the-user-reads)
  - [The key a command is held with](#the-key-a-command-is-held-with)
  - [Names and paths a page shows](#names-and-paths-a-page-shows)
  - [Names of the views of Metadata Matches](#names-of-the-views-of-metadata-matches)
  - [A run's counts go under its results bar](#a-runs-counts-go-under-its-results-bar)
  - [Alert labels](#alert-labels)
  - [A confirm that destroys data](#a-confirm-that-destroys-data)
- [Docs that follow the code — `covers` and `tools/docs-affected.php`](#docs-that-follow-the-code--covers-and-toolsdocs-affectedphp)
- [Time measurement](#time-measurement)
- [Testing](#testing)
  - [Never let the development machine decide what a test covers](#never-let-the-development-machine-decide-what-a-test-covers)
  - [A gate proves it inspected something](#a-gate-proves-it-inspected-something)
  - [Mutation testing](#mutation-testing)
- [External triggers use the HTTP API — never a cross-user CLI shell-out](#external-triggers-use-the-http-api--never-a-cross-user-cli-shell-out)
  - [One source of truth for Servarr connections](#one-source-of-truth-for-servarr-connections--never-getenvradarr_sonarr_servarr_)
- [The public API — `/api/v1` is a contract](#the-public-api--apiv1-is-a-contract)
- [Commands are argv lists — never `escapeshellarg()`](#commands-are-argv-lists--never-escapeshellarg)
- [The process environment](#the-process-environment)
- [The host platform](#the-host-platform)
- [Media kinds](#media-kinds)
- [SQLite connections go through `SqliteConnectionFactory`](#sqlite-connections-go-through-sqliteconnectionfactory)
- [Caching & cross-worker invalidation (`App\Core\Cache`)](#caching--cross-worker-invalidation-appcorecache)
- [Settings storage — one owner per key](#settings-storage--one-owner-per-key)
  - ["Automatic" settings — the app sizes it for this machine](#automatic-settings--the-app-sizes-it-for-this-machine)
- [Task options — three tiers, one owner](#task-options--three-tiers-one-owner)
  - [Renaming an option, a value, or a default](#renaming-an-option-a-value-or-a-default)
- [Task identity](#task-identity)
  - [Task names](#task-names)
- [Script tasks — the public set](#script-tasks--the-public-set)
- [Media Table control state (`MediaControlRegistry`)](#media-table-control-state-mediacontrolregistry)
- [ProcessOutcome — one resolution + orthogonal effects](#processoutcome--one-resolution--orthogonal-effects)
  - [File reports — every result says what happened to the file](#file-reports--every-result-says-what-happened-to-the-file)
  - [Skip reasons — declared on the task](#skip-reasons--declared-on-the-task)
- [Output-file identity — install through `FileInstaller`, never declare a replacement](#output-file-identity--install-through-fileinstaller-never-declare-a-replacement)
- [Moving a media file — `FileTransfer` owns every byte](#moving-a-media-file--filetransfer-owns-every-byte)
  - [A file's extension — `FileExtension` owns every read](#a-files-extension--fileextension-owns-every-read)
- [Reading a subtitle track inside a video — `EmbeddedSubtitleReader` owns every read](#reading-a-subtitle-track-inside-a-video--embeddedsubtitlereader-owns-every-read)
- [Scheduling — the scheduler enqueues, it never executes](#scheduling--the-scheduler-enqueues-it-never-executes)
- [Logging](#logging)
- [Secrets — `#[\SensitiveParameter]`](#secrets--sensitiveparameter)
- [Versioning](#versioning)
- [Custom PHPStan rules index](#custom-phpstan-rules-index)

## Backward compatibility

Tabularr's own code carries one way to do each thing, but what other people build on changes only
after a deprecation period. That covers the released database schemas, the `#[ScriptTaskApi]` set,
and every promise of VERSIONING.md, and the two parts below keep the code and the contracts apart,
so a shim inside the code is never defended as a contract and a contract is never broken as a
cleanup.

### No backward-compatibility code inside Tabularr

Code carries one way to do a thing: no legacy shim, no deprecated alias, no dual-format reader. A
`@deprecated` alias, a `LEGACY_*` constant, or a kept-in-case branch is the same debt under another
name, so delete it and update the callers in the same change.

What an install stores is converted rather than read two ways. "Old rows still carry it" is a
migration rather than a branch. A reader that accepts two spellings of one value while the old one
drains never sees it drain, because the branch teaches the old spelling and nothing stops the next
writer producing it. Convert the rows in a `MigrationStep` and narrow every reader to one value in
the same change.

Saved task options and the names Tabularr makes from a task's name are the one exception, and
they are read rather than converted. A step that rewrote them by name had to be written again for
every rename and run on a database of every released version, and each one missed the rows whose
shape it did not foresee. So an option declares each name, value, and default it had before, and
`SavedTaskOptions` reads every saved set through those declarations when it is loaded, while a
generated name stores the text around the task's label and takes the label the task has now. This
is not a reader that waits for an old spelling to drain, because every writer stores the current
names and the version of the options, and `TaskOptionHistoryTest` refuses an earlier name that an
option has now. [Task options](#renaming-an-option-a-value-or-a-default) and
[Task names](#task-names) give the rule.

### Public contracts and their deprecation period

A public contract is what a user's install, script, or program relies on across an update, and from
the first public release it changes only as the table below says. Each row names how long the old
form keeps working, and every change to a contract is named under Before You Update in the release
that makes it.

| Contract | Deprecation period | Held by |
|---|---|---|
| Released database schemas | A migration step that shipped in a release is never edited, so a mistake in one is repaired by a new step. No step that a public version needs is deleted, so `MIN_SUPPORTED_VERSION` never rises above the first public release's schema, and every public version updates directly to any later one until 2.0. | `ReleasedSchemasTest`, which reads `tools/released-schemas.json` |
| The `#[ScriptTaskApi]` set | Until 1.0, a class leaves the set, or a public method of it changes its signature, only in a MINOR release. From 1.0 on that happens only in a MAJOR release, announced at least one MINOR release before. | `ScriptTaskApiInventoryTest`, by the rules of SCRIPT_TASKS.md [The public set](SCRIPT_TASKS.md#the-public-set) |
| VERSIONING.md [What a user is promised](VERSIONING.md#what-a-user-is-promised) | `/api/v1`, `/hooks/`, `/api/health`, backups, settings files, and settings keep the promise of their row there. From 1.0 a breaking change to `/api/v1` becomes `/api/v2`, served beside v1 while the `Deprecation` and `Sunset` headers announce v1's end. | The tests each row of that table names |

A break outside these rules, or of a name the command line takes for a task, is the maintainer's
decision, and it is named under Before You Update too. A second version of a contract, such as
`/api/v2` beside `/api/v1`, is the one case where two ways of doing a thing stand together in the
code, and the old one is deleted when its deprecation period ends.

## Schema changes

A schema change is a migration, and the recipe has three parts, all in one change:

1. Bump `SchemaMigrator::SCHEMA_VERSION`.
2. Edit `CurrentSchema` so a fresh database builds directly to the new shape.
3. Add one versioned `MigrationStep` to `SchemaMigrator::migrationSteps()` so an existing
   database walks forward.

Steps 2 and 3 are both required, because a fresh install runs only `CurrentSchema` and an
existing install runs only the steps. Enforced: `SchemaMigrationChainTest` for the gaps,
`SchemaConvergenceTest` for migrated matching fresh. runtime.db follows the same recipe with
`RuntimeSchemaMigrator::SCHEMA_VERSION`, `RuntimeSchema`, and a `RuntimeMigrationStep`, and
`RuntimeSchemaMigratorTest` enforces both halves. The steps and the migration runtime live in
`App\Core\Database\Migration`, and the schema classes in `App\Core\Database\Schema`.

A step's number is final only when its branch lands. When `develop` already holds the number, the
landing renumbers the branch's new steps to the next free numbers and tests the result, and
`php tools/gate.php renumber` does the same in the branch before then, as
[MERGE_GATES.md "Renumbering a schema step"](MERGE_GATES.md#renumbering-a-schema-step) describes.
Write a step's number only in the places that section lists, such as the step's names, the `return`
of `targetVersion()`, and a version with its letter like `V292`, because a number written anywhere
else refuses the renumbering.

A step holds its memory to a batch of rows, because an update runs under the package's PHP
memory limit of 128 MB whatever the size of the library, and a step that runs out of memory stops
every update of that library until a person goes back to the older version. Read a batch at a time
with a `LIMIT` keyed on the last ID read, or over a batch of IDs, or stream the rows with
`fetchUntil()` or a `fetchArray()` loop, and never read a whole table into PHP with `fetchAll()`.
Enforced: `SchemaStepReadMustBeBoundedRule`, for every class in `App\Core\Database\Migration`,
with the shipped steps that read a whole result of rows a person makes listed with their reasons,
and `SchemaStepMemoryTest`, which runs each step under that limit on two sizes of library and
fails a step whose peak heap grows with it. DATABASE.md "Schema and migrations" has the rest.

A step's `describe()` names what Tabularr is doing while the step runs, because the Updating the
Database page shows it after "Step N of M:" and after "Failed while". It starts with the -ing
form of a verb and has no closing period, such as "Recording the files a scan could not read",
and the rest of it follows "Prose — text the user reads". Enforced: `MigrationStepNamesTest`,
for the steps of both databases and the backup before the first step.

A fix of a rule that works out a value from a MediaInfo read, such as a file's length counted from
the start of its clock or a video's bitrate figure, is not a schema change. It is a new version of
`App\MediaInfo\MediaInfoDerivation`: raise `VERSION` and name the columns the new rules change under
the new number in `CHANGED`. Each general row stamps the version that worked out its file's values and
each row keeps MediaInfo's own value of every field a rule changed in `given_json`, so
`MediaInfoDerivationDuty` works out every file of an older stamp again in the background, and until
it has, the Media Table shows each waiting value faded and its filters leave the file out. A step
copies no rule. MEDIAINFO_READS.md "Values Tabularr works out" has the rules.

A step that changes the shape of a column, filter, or style preset calls
`PresetShapeMigration::apply()` with a `PresetShapeChange` class, which every import of a preset file
calls too. See [PRESET_TEMPLATES.md "A change of shape"](PRESET_TEMPLATES.md#a-change-of-shape).

A step that leaves data for a later run to fill, such as a column that arrives empty, also
implements `LeavesRefreshOwed`. Each `OwedRefresh` it declares names the run that fills the
data and says what the data is for. The migrator records it for the libraries it affects, and
Settings → Libraries offers that run to the user. `OwedRefreshCatalogTest` holds every
declared preset to `ScanGates`. See
[HEALTH.md "Owed refreshes"](HEALTH.md#owed-refreshes).

`media_files` is the one table a migration may not widen. It is the append-only backbone,
where no row is ever hard deleted and a rename or replacement inserts a new row, so a column
is paid for on every row of a table that only grows. Twelve columns is the shape. A fact
true of a subset of rows goes in a side table keyed by `media_file_id`, as
`media_file_trash_entries` does. What happened to a file goes in `media_file_events`, and
regenerable data goes in the `mediainfo_*` tables or a cache. Enforced:
`MediaFilesBackboneMustNotGrowRule` on the ALTER, at the line that writes it, and
`MediaFilesBackboneColumnsTest` on the resulting column list.

A row records one version of a file, so an UPDATE never rewrites its path, name, size,
modification time, edge hash, or creation time. A file that changes at its own path gets a new
row, and the old row is soft-deleted as `changed`. An UPDATE writes only `deleted_at`,
`deleted_reason`, `media_item_id`, and `library_id`, with one exception. A scan or a restore
fills an edge hash that is NULL, because a file that could not be read when its row was written
has none, and a stored hash is never rewritten. Enforced:
`MediaFilesVersionColumnsAreWriteOnceRule`, which allowlists V123's path repair and lets
`MediaFileLifecycleRepository` fill the hash where it is NULL.

A change to a title's folder, to the title it is merged into, or to a choice a person makes on
it is recorded in its Title History by triggers, inside the writer's own transaction, so no
writer can change a title without its record. A trigger cannot know who acted, so a folder row
says Tabularr and a choice row says a person, and a writer whose change is another's, such as a
merge that copies a person's choices, runs inside `TitleHistory::record()` with the cause. A
writer that follows a folder a scan found renamed or moved records `TitleChangeCause::found()`,
because another app or a person moved it.
Enforced: `TitleChangeWritersRule`, which lists the classes that may write each recorded table
or column, so a new writer decides its cause where it is added. See MEDIA_IDENTITY.md
"Title History".

A stored path changes in place in three cases, and each changes how the path is spelled
rather than which file it names. V63 changed every separator to `/`, V123 repaired paths a
trim had damaged, and `MediaLocationMover` moves every path under one location to another.
A rename by a task or the file dialog still inserts a new row.

### Template fixes are file changes

A fix of a shipped column, filter, style, or track template, or of a starter Auto Tagging rule, is a
change of its file under `web/assets/templates` and nothing else, never a schema step and never a list
of the forms it had. Every copy of a template keeps a `TemplateRecord` of the template and of itself as
it was saved, and `TemplateCopyFollow`, `TrackTemplateCopyFollow`, and `StarterRuleCopyFollow` give a
copy that nobody changed the template's present form at the next start,
so no step has to find the copies of a template by their name, by the template's ID, or by the text
of an earlier form. A copy a person changed in any way, its name included, is theirs and stays as it
is. A template's file name is its ID, which its copies keep, so a fix keeps the file's name, and a
template under a new file name is a new template whose copies follow nothing. A step that changes
the shape of every saved preset alike through a `PresetShapeChange` names no template and is no
template fix. Enforced: `TemplateFixesShipAsFilesTest`, which fails a step after 352 that writes
`ui_presets`, `task_presets`, or `tag_definitions` and names a shipped template or starter rule, a
SHA-256, or the folder of the templates. See
[PRESET_TEMPLATES.md "Copies follow their template"](PRESET_TEMPLATES.md#copies-follow-their-template).

## Follow the Happy Path

Handle the failure, empty, and edge cases first with early-return guard clauses, then let the
real work run flat at the top level. Never bury the happy path inside
`if ($result->isSuccess()) { … }`, and never stack nested `if`s that could each be an early
return. This is not a never-nest rule, and a loop, real branching, and a single conditional
are all fine. Consuming a failure into a default (`return [];`) is allowed only after the
Result was logged, as below.

Enforced: `ResultHappyPathBuriedRule`, `DeepNestingGuardClauseRule`.

---

## Result Class (No Exceptions)

Errors are values. Full patterns, examples, and the enforcement architecture (including why
auto-logging from `__destruct()` is rejected): [`RESULT_FLOW.md`](./RESULT_FLOW.md).

- Every `Result` is logged before it dies. Log at the point where you inspect it, with
  `$this->resultHandler->log($result, __METHOD__)`, which is idempotent, so log-then-propagate
  is safe and normal. Whoever finally consumes a result logs it before discarding it. Never
  drop one on the floor, and never swallow a failure into a default without logging first.
  When translating across layers, `->withCause($inner)` folds the inner message into the outer
  log line.
- Never throw, and return `Result` up the chain. A third-party or engine exception is caught
  at the adapter class that wraps the library and translated to a `Result::*Failure()`. An
  exception never crosses one of this project's layer boundaries, and a `catch` never
  swallows one. Three kinds of `throw` are sanctioned, each on the rule's allowlist with its
  reason:
  - A fatal bootstrap failure, such as an unreadable `config.json`.
  - A `LogicException` tripwire on a path a test or a rule already keeps unreachable, such
    as `SettingsRegistry::default*()` on an unregistered key.
  - The SQLite wrapper classes, which keep the throwing contract of the extension they
    replace, and `MainDatabasePermit`, which refuses an open as an unopenable file does.
- Use the subtype factories (`Result::databaseFailure()`, `::commandFailure()`, …) rather than
  the generic `failure()`. Build a success with the typed factories
  (`successWithArray/Int/Object`).
- `Result` is generic, so always annotate the payload: `@return Result<T>`, or `Result<null>`
  when there is no payload. A failure is `Result<never>` and fits any producer. One unwrap
  method exists, `getValue()`, and there are never per-type getters.
- Check `isFailure()` or `isSuccess()` before `getValue()`, and never use a `Result` in a
  boolean context. `getValue()` on a failure fires an `E_USER_WARNING` tripwire.
- Log levels are the `App\Core\Models\LogLevel` enum rather than strings, and the factory
  defaults cover almost every call.
- A severe failure surfaces to the user at an output boundary, meaning a task, a controller, or
  a command, and is never dropped.

JSON data uses `Json::encodeValue()`, and an encoding failure stops the write with a failure
Result. Log text and every answer, header, and notification use `Json::encodeDisplayValue()`,
which writes a byte that is not UTF-8 as U+FFFD. A path the app reads back, in a column, a file of
its own, or a message to its own child, uses `Json::encodeStored()` and `Json::decodeStored()`,
which keep its bytes. Those bytes never leave the app as JSON, and a path that names a file never
uses replacement encoding. JSON decoding uses `Json::decodeValue()` and checks its error text, and malformed
JSON we stored ourselves is logged before a caller uses an empty fallback.
Enforced: `JsonEncodeMustUseJsonRule` and `JsonDecodeMustUseJsonRule`, with the reasoned
adapter boundaries and frozen migration steps listed on each rule class.

JSON that a request carries inside a form field, a query parameter, or a pasted file is decoded
with `App\Core\Http\RequestJson`, which holds that second decode to the memory and member limits
of the request body it came in, so a route or the service it hands the text to never decodes it
with `Json` itself. docs/SECURITY.md "Request bodies" has the limits.
Enforced: `RequestInputMustUseRequestJsonRule`, which follows a value read from a request through
variables, lists taken apart into variables, calls, arguments given by name, text properties, text
return values, and `strtr()` and its kin, and whose class docblock says what it does not follow.

Enforced: `ResultMustBeHandledRule`, `ResultMarkHandledOutsideHandlerRule`,
`ResultGetValueRequiresSuccessCheckRule`, `ResultNotUnwrappedInBooleanContextRule`,
`ResultNotCheckedAfterAssignRule`, `ResultFailureMustUseSubtypeHelperRule`,
`NoThrowOutsideBootstrapRule`, `NoCatchWithoutResultTranslationRule`, plus `#[\NoDiscard]` on
every factory.

---

## Casting `mixed` Values (PHPStan)

PHPStan flags bare `(int)`/`(string)` on `mixed`. Fix order:

1. When the shape is known, which covers this project's API contracts, DTOs, and value
   objects, fix the type at the source with a precise annotation
   (`array{id: int, name: string}`), and no cast is needed.
2. When the value is unknown or untrusted, such as a raw `json_decode` or an
   external payload, use `App\Core\Utils\Cast` (`toInt`, `toString`,
   `toPositiveIntOrNull`, …).

Never replace a flagged cast with another bare cast. `Cast` is for untrusted input alone, and
a value from this project's own SQLite rows uses `RowCast` inside `fromRow()` or a Builder,
never at a call site.
For request parameters use the typed `Request` accessors (`getIntQuery()`, `getStringInput()`,
`getRouteId()`, `*OrNull` variants) instead of hand-wrapping `Cast`.

---

## SQL & Database Handling

Datetime storage is UTC instants with local presentation. A DB column that represents an
instant (`created_at`, `queued_at`, `last_run_at`, …) uses canonical naive-UTC text
`Y-m-d H:i:s`, which matches `CURRENT_TIMESTAMP`, and is written via
`App\Core\Utils\DbClock::now()` or `fromTimestamp()` rather than `date()` or a local-time
`DateTimeImmutable`. Only `DbClock` calls `gmdate()` in that format, which
`DatabaseTimestampMustUseDbClockRule` enforces. Never mix text shapes, meaning naive, `...Z`, and offset, in one column,
because that breaks lexical chronological ordering. Normalize an external instant with
`DbClock::normalize()` at the adapter boundary. A calendar date (`release_date`) and a
source-owned string (`encoded_date`) keep their source representation. A log timestamp is
different, and uses the configured timezone with an explicit offset (see
[Logging](#logging)).

A `LIKE` pattern built from what a person types goes through `App\Core\Database\LikePattern`
and pairs with `ESCAPE '\'`, so a `%` or an `_` in a search matches that character rather than
any text, and no class keeps its own copy of the escaping.

A statement error is never swallowed.

- `prepare() === false` means the SQL is invalid. Log at error level with `lastErrorMsg()` and
  return `Result::databaseFailure(...)`, never `null` or `[]` as if it were "no rows".
  Enforced: `SqlitePrepareErrorMustBeLoggedRule`.
- Distinguish the error classes. `SQLITE_BUSY` and `LOCKED` retry with backoff via
  `SqliteStatementRunner` and `SqliteRetryPolicy`, and a retry loop is never hand-rolled.
  `SQLITE_READONLY` and a permissions error are permanent and surface
  `SqliteBusyRetry::formatUserError()`. Anything else is a bug and a loud
  `databaseFailure`.
- Always use prepared and bound statements, and never `query()` or `exec()` with an
  interpolated value, however trusted. An `IN (...)` test is `SqlFragment::inList()`, and a
  bare run of placeholders is `SqlFragment::placeholders()`, or `SqlFragment::positional()`
  for `?`. One `SqlPlaceholderAllocator` serves every run in a statement, because two
  allocators both start at `:v1` and one binding replaces the other with no error. A
  placeholder loop is never hand-built.
- `finalize()` every `SqliteResultSet` and free the statements, because a long-running worker
  otherwise leaks handles and WAL locks.
- Schema changes go through `SchemaMigrator` alone, per the recipe at the top, with no ad-hoc
  `ALTER TABLE`. An idempotent `CREATE TABLE IF NOT EXISTS` is sanctioned only for a cache
  table.
- `VACUUM` is weekly and never opportunistic. It exclusive-locks the whole database file, so
  it runs from the Optimize Databases schedule and from the Settings → Database button, and
  never after a library add or remove, a scan, a purge, or a large ingest. See
  [Scheduling](#scheduling--the-scheduler-enqueues-it-never-executes).
- Multi-statement writes go in a transaction (`SqliteTransactionRunner`).
- Repository reads go through `SqliteStatementRunner`, with no hand-rolled `fetchArray()` loop.
  Enforced: `NoRawFetchArrayInRepositoryRule`.
- `fetchOne()` owns the `LIMIT` on the statement it runs. It appends its own `LIMIT 1`,
  so SQL that arrives with a top-level one is refused with a `databaseFailure` naming the
  rule, before anything is prepared. Two of them is `LIMIT 1 LIMIT 1`, which SQLite reports
  at prepare time only, and a caller that answers a read failure by declining to act then
  holds a guard that never fires. A `LIMIT` inside a subquery is untouched.
  Enforced: `FetchOneMustNotIncludeLimitRule` statically, `SqlLimitClause` at runtime.
- A pre-flight that protects data fails closed. A guard deciding whether a destructive
  or bulk action proceeds refuses that scope when its query fails, and logs the failure at
  error level. A database that cannot answer is not an answer of "small enough". The guard
  also gets an integration test running its real query against SQLite, because every caller
  stubs the repository and a stub proves nothing about the SQL.
- A read over a library-sized table is bounded, and binding its parameters is not what
  bounds it. `fetchAll()` and `fetchColumnList()` materialize every row, and over
  `media_files` and friends (see `SettingsRegistry::LIBRARY_SCALED_TABLES`) that is
  hundreds of thousands of rows against a 256 MB web tier. Bound it with a top-level
  `LIMIT`, an `=` or `IN` on a column `SettingsRegistry::ROW_IDENTIFYING_COLUMNS` lists, or a
  bare-aggregate projection. `library_id` and `connection_id` are not on that list, because
  one library or one connection holds a large share of the rows. The `=` or `IN` compares the
  column with a value, a placeholder, a number, or a text, or with a list of them, such as
  `IN (SELECT value FROM json_each(:ids))`, because a join's `ON d.id = m.dir_id` compares it
  with every row of another table, and `IN (SELECT id FROM temp.changed)` with as many rows as
  that table holds. A kept Folder view's catch-up read every changed row through both and ran a web
  worker out of its 256 MB. Otherwise stream it with `fetchUntil()` and keep only what you need,
  or do the work in SQLite over a TEMP table, so the rows never reach PHP. A read that is
  bounded by something the SQL cannot show, such as a PHP-side count guard or a projection so
  narrow the whole library fits, says so inside its SQL with `/* bulk-read-allow */`, or with
  `/* bulk-read-allow: <what bounds it> */`, and the number.
  Enforced: `BulkReadMustBeBoundedRule`. This rule is about the size of a result, and
  `QueryPlanAuditor` is about the shape of a plan. Both out-of-memory failures seen in
  production planned as clean index seeks.
- The media-table query builder is parameterized: value-carrying conditions are
  `SqlFragment`s, `build*` returns `BuiltQuery` (sql + bindings). Never reintroduce
  hand-quoting, and only a validated list of integer IDs stays inlined, for the
  bound-parameter limit.
  Enforced: `MediaQueryMustBindValuesRule`.
- A media table field key such as `general.extra` is stored user data, and it never follows
  its column. Presets, tag rules, sort links, filter URLs, and rename templates store it. A
  column rename adds one entry to `MediaFieldColumns`, and every SQL generator a field key
  drives reads the column through `MediaColumnReferenceCatalog::physicalColumn()`, qualified
  by its table or alias. SQL that names a column itself, such as a calculated field, a
  writer, or the query builder's own joins, changes with the rename step as before.
  Enforced: `MediaFieldColumnsTest` for the published keys and the schema,
  `MediaFieldColumnsRenameDrillTest` for the generators.
- A value is bound and an identifier is quoted, and nothing else is interpolated into a
  statement. `str_replace("'", "''", ...)` is the fingerprint of the third thing, which
  is hand-escaping a value into a literal, and it is refused anywhere in `App\`.
  A table, column, alias, or index name cannot be bound, because SQLite has no
  placeholder for a name, so it goes through `SqlIdentifier::quote()`. That returns a
  `SqlIdentifier`, so a name quoted once carries the guarantee in its type wherever the
  SQL is assembled, and a name it refuses becomes an identifier no schema can hold,
  which fails the `prepare()` with `no such table: sql identifier refused` rather than
  running.
  Enforced: `MediaQueryMustBindValuesRule` for the escape and
  `SqlInterpolationMustBeIdentifierOrFragmentRule` for the hole. The second reads the
  SQL argument of every statement-runner and `SqliteConnection` call, and a placeholder
  run built through `SqlFragment` is a hole it accepts. A statement it cannot read through,
  which is one assembled in a variable, says why at the site with
  `/* sql-identifier: <where it was validated> */`. That is a comment to SQLite as well
  as to a reader, in the idiom `/* bulk-read-allow */` already uses.

### Schema naming

App-owned table names are plural snake_case nouns. Name a table for its rows, including
side tables and runtime tables. `people` is an irregular plural. SQLite's internal tables
and generated full-text search tables follow SQLite's naming instead.

A table's name starts with its family, the entity its rows belong to, and then says what a
row is. A family is the singular of its parent table, such as `media_title` for
`media_titles`, or a name `SchemaNamingTest` lists with one sentence.

An entity of two words is written as one word, as `mediamanager`, `mediaserver`,
`mediainfo`, and `metadataprovider` are. The separator marks a subtype, so `media_manager`
would read as a part of media.

A family is never a service or a brand, because another service may join it. A file format
is an entity of its own, as `nfo` and `plexmatch` are. A family may span both files, and
what a loss costs decides the file, as DATABASE.md "Two files" says.

| A row is | The name |
|---|---|
| Work that must still be done | `<family>_owed_<what>`, as `scan_owed_work_items` |
| A source's answer that it holds nothing | `<family>_absences` |
| A person's decision | `<family>_choices` |
| A stored answer the app can make again | `cache_<what>` |
| Part of one run | `job_<what>`, gone with the run |
| Kept past the run | `task_<what>` |

`jobs` holds the runs, `job_listed_files` every file of a run, and `job_files` the files
with details. A column that holds another service's ID starts with `remote_`. The IDs every
service issues, `tmdb_id` and `tvdb_id`, keep their names. A column that names another
table's key is that table's singular and the key's name, as `connection_id` and
`connection_config_key` are.

A soft-deleted row has a nullable `deleted_at` instant. `is_archived` and `revoked_at`
describe different states and keep those names. Columns that store JSON end in `_json`,
including encoded arrays and objects. A column holding comma-separated text or a setting
value that may have several formats is not a JSON column.

An app-owned enumerated value uses `kind`, or a qualified name ending in `_kind` when the
subject needs to be explicit. A column that mirrors a `config.json` key keeps that key's
spelling. A column that mirrors a field or vocabulary owned by an outside format keeps
the source name when translation would hide the field it represents. Examples are
`connections.type`, `library_paths.media_type`, and MediaInfo's `scan_type` and
`release_type`. A source value copied into a canonical app field does not exempt that
canonical field.

`SchemaNamingTest` builds both fresh database schemas and inventories the names against
these rules. It fails a table outside every family, a family no table uses, a retired word
such as `pending` or `probes`, and a service's name in a table or column. It reads the
JSON columns from the schema, and fails a column that code writes `Json::encode*()` output
into without the suffix. Its violation list is empty, so a step that adds a name outside
these rules fails the test.

### Database row models — `final readonly` + `fromRow()`

A row that crosses the repository boundary becomes a typed model, which is the single place casting happens:

- `final readonly` class, promoted constructor properties, static `fromRow(array $row): self`
  casting each column via `RowCast`. No getters that just `return $this->x`.
- Incremental assembly uses a dedicated mutable `*Builder` whose `build()` returns the
  immutable model, so the object that escapes is never mutable.
- No `(int)` or `Cast::` on a DB-row value at a call site, because a caller reads typed
  properties.
- Do not pay for a model you do not use. An existence check, a count, a scalar, an ID list,
  and a narrow repo-internal projection stay model-free, as a `Result<int>` or an annotated
  shape.
- Sanctioned mutable exceptions (documented, not converted): key-value stores (`app_settings`),
  `MediaTableRow`'s dynamic bag, processing-pipeline state (e.g. `SrtLine`, `ScanState`),
  accumulators.
- MediaInfo is read as a typed `MediaInfoRecord`, through `MediaInfoService` for a task's
  file or `MediaInfoRepository::findRecordByMediaFileId()` by ID, and never decoded from
  stored JSON at a call site. Both give a file whose stamp is older than
  `MediaInfoDerivation::VERSION` with its values worked out again by the present rules, so a task
  judges a waiting file by the values it will hold. The raw row readers on `MediaInfoRepository` serve the file's
  MediaInfo dialog alone.


---

### Speed checks

A change to a statement the Media Table can read is timed before it lands, and against the last
release as well as against `develop`, because several small changes in one version add up to a
slowdown that no single branch shows. Such a statement is one of the table's own, a calculated field
of `CalculatedFieldCatalog`, a filter, a sort, or anything they share, such as `SameIdentitySql`.
[TABLE_BENCHMARK.md](TABLE_BENCHMARK.md#when-a-change-is-timed) says how.

A speedup carries a check that runs in the gate and fails when the speedup is undone, because a
slowdown found in a live server's slow request lines has already made a person wait. A timing
cannot be that check, since it moves with the machine's load, so the check is one of four things
that do not:

- A query plan. The plan seeks the index the speedup chose and scans no large table, on the schema
  a fresh install builds and with a large library's planner statistics, so SQLite plans as it does
  on a server. `HotQueryPlansOnLiveStatisticsTest` loads those statistics from
  `Tests\Support\Database\LiveLibraryStatistics` and plans the real statement: one a builder
  makes, or every statement a repository runs, recorded with `SqliteConnection::recordingStatements()`.
  A plan test on a table of a few rows says less, because SQLite seeks almost anything in a small
  table, and an index copied into the test passes while the schema lacks it. A plan names a table by
  the alias the statement gives it, so a test that refuses `SCAN media_titles` also refuses the scan
  of each alias, such as `SCAN kept`. A table that is a queue,
  such as the owed work ledger `scan_owed_work_items`, is also planned on the statistics of a table of
  one row, because a queue is often analyzed while it is nearly empty, and on them SQLite reads a
  whole reason in the order of its IDs to save sorting the one row it expects. A read that a run
  makes once for each file seeks its index by name with `INDEXED BY`, as
  `OwedFileRecordRepository::at()` does.
- A statement count. `HotRequestStatementsTest` serves each request a person waits on, steady and
  on a second worker, and holds it to the statements it runs now, counted with every repeat through
  `SqliteConnection::countingStatements()`. A change that needs a statement more raises the request's
  budget in the same diff, where a reviewer sees it.
- A kept count never counted live. The same test fails when a steady request or the second worker
  counts again a value `SharedCounts` stores for every worker, or counts a Folder view's files that
  the kept count in `cache_folder_counts` answers. Its library has more folders than a block holds
  rows, so the Media Table in Folder view lists only some of them and cannot take the view's totals
  from the folders it lists, which is the page a person's first load after an update meets.
- A count of rows read. `WholeLibraryStatementsReadItOnceTest` runs each statement that reads the
  whole library, every rollup of `CalculatedFieldCatalog` and every field's filter included, over a
  small library and over one that holds four times as many of one thing, such as the episodes of a
  season, the copies of an episode, the tracks of a file, or the people credited, and counts the rows
  SQLite reads of each table. A statement that searches again for every row reads many times more
  rows where one that reads the library once reads as many more as the library grew, so the test
  fails on the first and passes on the second however busy the machine is. A page's read of a rollup
  reads no more rows in a larger library, and for a value of one file or one episode no more in a
  longer season. A field added to the catalog is covered without a change to the test.

The count holds rows of tables only, so the test asks the plan whether a statement reads a list it
made itself, such as a `WITH` table or the values of a JSON text, to its end for each row, and it
refuses `NOT IN` over two columns, which reads its whole list for each row it does not find. It does
not see a window whose frame excludes rows, which SQLite works out again for each row, or the time a
function or a long text takes, because neither reads a row of a table. Time a statement that uses
one over a large library by hand.

Every class that runs SQL for a request a person waits on is named by a test that reads
`EXPLAIN QUERY PLAN`. The requests are the Media table and its counts, the title page, search, the
top bar, and Metadata Matches, and `HotRequestQueriesHavePlanTestsTest` follows their controllers'
constructors to every class that runs SQL. The classes that had no plan test when the rule came are
listed in `tests/Unit/Meta/fixtures/hot-queries-without-plan-tests.txt`, which only shrinks, so a
class newly reached carries its plan test from the start. A new query in a class already named is
not caught by the guard, so its author adds its plan to the class's plan test.

Every index a fresh database holds is named by a plan test that holds it in the plan of the
statement it serves, and `EveryIndexIsNamedByAPlanTestTest` fails for one that is not. SQLite picks
an index by itself, so a search of the code for an index's name finds nothing, and an index can look
unused while a statement of a large library reads it. A new index therefore carries its plan test,
and removing an index fails the plan test that proves it is used. A unique index is kept for the rows
it refuses, and any other index kept with no plan test stands on the guard's `KEPT_WITHOUT_PLAN_TEST` with
its reason. The indexes that had no plan test when the guard came are listed in
`tests/Unit/Meta/fixtures/indexes-without-plan-tests.txt`, which only shrinks, so removing one of them
fails the guard until the list changes too. No index is removed without a decision that names it,
and one that looks unneeded is kept and shown with its plans on a large library to whoever decides.

Before each release, `tools/speed-run.php` times the same requests and a plain library scan on a
large library and names any that got more than a fifth slower than the release before, as
[VERSIONING.md](VERSIONING.md#release-procedure) and
[TABLE_BENCHMARK.md](TABLE_BENCHMARK.md#the-timed-speed-run) say.

## Paths — `PathNormalizer` is the single normalizer

Path identity decides the `title_path` natural key, the per-path locks, and scan
reconciliation, so `App\Core\Utils\PathNormalizer` is the only normalizer. It has two
intents, kept separate:

- The canonical storage form is `normalize($path)`: forward slashes, trailing slash
  stripped, and case-preserving. It is what the DB stores, so a normalized string equals the
  stored one. `isDescendantOrSelf()` and `pathsOverlap()` build on it.
- A path that names something on disk is used exactly as given. A name may begin or end with
  a space or end with a dot, so no layer between the walk and the database trims one, and
  `normalize()` does not either. Text a person typed into a field is trimmed by the code that
  reads the field. `isBlank()` is the test for an entry that names nothing, which is the one
  case `normalize()` answers with the empty string.
- Filesystem equality is `equalsOnDisk()`, `isAncestorOrEqualOnDisk()` and `onDiskKey()`, which
  also case-fold on a case-insensitive filesystem. They answer "same file on disk?" and key a
  path-keyed map, and are never used for a stored value, because the fold is lossy.
- Presentation is `forDisplay()` and `displaySeparator()`, which give one separator style
  throughout, decided by the path's own root, so a drive letter or a `\\` UNC takes `\` and
  anything else takes `/`, and never by the host. The canonical form joins with `/`, so a
  Windows path reaches a view spelled two ways at once
  (`C:\ProgramData\Tabularr/logs`). The rewrite is one-way, because `\` is a legal POSIX
  filename character, so a `/`-rooted path is never touched. It is display only: what is shown
  never becomes what is stored, compared, submitted, or put in a `data-*`.

No view formats a path itself. Views take one of two helpers from
`partials/_path-display.php`: `$showPath()` for a media path, which goes through
`Web\Presenters\PathDisplay`, applying the `ui.path_display` choice and then `forDisplay()`,
or `$showHostPath()` for a path on the machine running the app, meaning a log, database, or
backup directory, which is never mount-translated and takes `forDisplay()` alone.
`client-paths.js` mirrors both for the JS-built surfaces.

Mount topology is configuration, not code: `path_mappings.client_mounts` plus the explicit
`path_mappings.client_filesystem` in config.json, which becomes a `MountMap` applied through
the injectable `MountMapResolver`. Never infer the client filesystem from slash direction: Windows accepts
both separators and canonical storage uses `/`. Never a compiled-in mount constant.

Enforced: `SinglePathNormalizerRule` reserves `normalize(string $path)` and rejects the
canonical trim and slash expression, with or without the whitespace `trim()`, wherever it
appears: an aliased helper, a closure, a view partial, and top-level code alike.

### A NUL byte is refused where a path comes in

A path with a NUL byte names no file, and PHP throws for one, so Tabularr refuses it where it
takes a path or a file name in from outside and never where it reads a stored one. Neither
database then holds such a path, and no read needs a check, a trigger, or a constraint of its
own. A request is swept in `Request` and `RequestBody`, the JSON inside one in `RequestJson`, a
connection's paths in `PathMapper`, and a settings file, a command line's `--option`, and the
online presets each where they are read. `NulByteSweep::of()` leaves out each text that holds
the byte, which a reader then treats as not sent, and gives each refusal as
`PathNormalizer::refuseNulByte()`'s failed Result at Warning, which names where the text came
from, so one bad path is logged and the rest goes on. A new intake of text from outside, such
as an import read from a file or the answer of a program that is not a connection, sweeps what
it decodes in the same way and joins the list in `InputNulByteIntakeTest`.
[PATHS.md](./PATHS.md#names-with-a-nul-byte) lists every intake and what it does.

Enforced: `InputNulByteIntakeTest` fails on code that reads PHP's request input around
`Request`, and on a listed intake that stops checking. `RequestInputMustUseRequestJsonRule`
keeps every decode of request JSON in `RequestJson`, and `PathMapperRefusalLogTest` keeps every
mapper's refusals logged. No rule finds a new intake of a file or of another program's answer,
because its decode looks like the read of a stored value, so this section is where a developer
adding one learns the rule.

---

## Media identity is durable — never auto-delete it

The identity chain (`media_titles → media_volumes → media_entries` + `media_entry_items` →
`media_items`) is kept indefinitely, because file records come and go and identity does not. That is what
makes history and self-healing (a returning file reconnects to the *same* item ID) work.

- Never delete an identity row as a side effect of a scan, a missing file, or a library or
  path removal. Those soft-delete `media_files` and keep `media_item_id`, and only the
  regenerable `mediainfo_*` and `mediamanager_files` data is purged.
- One path deletes identity, and that is the explicit user-confirmed purge in
  `LibraryDataPurger`: `purgeByPath` and `purgeByLibrary`, and the narrower sets
  MEDIA_IDENTITY.md lists under "The one destructive path". A person's Split Apart takes back only
  the empty items, episodes, and seasons that its own merge made, through
  `TitleMergeRepository::deleteMadeIdentity()`.
- Resolve identity rather than recreating it. A new file goes through
  `MediaItemIdentityResolver::resolveItemIdForEntries()`, which finds the title by `title_path`
  and the episodes by season and episode number. Every file gets its line from
  `MediaIdentityRepository::lineOf()`, and no writer finds a line by its episodes alone, because that
  would put a second copy on the first copy's line. A writer that knows which row the file had passes
  its ID, so the file's own line goes along to its new place. A writer that knows the file starts a
  line, such as a split's part, says so. The rule otherwise continues a line of the same place whose
  file is gone, and starts a new line where there is none. A side file gets a line of its own the same
  way, which names the line of the video it is named after in `video_item_id`, and no writer puts a
  side file on a video's line.
- An episode, a track, a film, or an extra is the identity, and a `media_items` row is the line of
  versions of one physical file that holds it, so two copies of an episode are two items with the
  same links, and a subtitle is a line of its own beside its video's. `kind` says what the file is,
  `media`, `companion`, or `extra`, and a reader learns what a line holds from its links and its
  extra, never from its kind. A read that asks about the identity rather than one file's line, such
  as a count of the files on an episode or a title's running time, finds the other items through
  `SameIdentitySql`, with `itemIds()` for one file or a page and `keyedItems()` for the whole library.
  A read that adds up or counts episodes groups by each one a line holds, `heldKey()`, because a file
  of two episodes and a file of one of them share that one alone, and a read that adds up files takes
  each file once, however many links it has. A read that asks whether an episode has a file on disk counts only a line that
  holds its entries for itself, `MediaItemKind::holdsItsEntriesSql()`, and a read of a subtitle's
  checks or its row of the New Subtitles page goes to the video's line, `COALESCE(video_item_id, id)`.
  The link history of a line is kept in `media_entry_item_spans`, which `replaceItemEntryLinks()`
  writes for every link it drops.
- The mkvmerge metadata cache in `runtime.db` is disposable and touches no identity.

Enforced: `IdentityDeleteMustUsePurgerRule` (the `deleteOrphaned*()` methods are callable only
from `LibraryDataPurger`), `MediaFileRepositoryCleanupTest` (no per-scan purge of
orphaned titles exists).

[`MEDIA_IDENTITY.md`](./MEDIA_IDENTITY.md) has the full model, the cleanup-path matrix, and the
self-healing walkthrough. Read it before changing scanner, cleanup, or purge code.

---

## A library scan fills what it finds — refreshes belong to Scan & Update

A plain `library-scan` fills in everything the items it finds need, from every source,
and asks no source again about what that source already answered. A scan that finds nothing
new and holds no unanswered record does no remote work at all, not a little and not one cheap
query per library path.

- Fill a new item in the scan that finds it: media managers, media servers, Lidarr, metadata
  providers, and name matching. Leaving any of it to Scan & Update is the violation.
- Scope that work to `ScanState`'s changed-title ledger (`noteChangedTitlePath()` and
  `getChangedTitlePaths()`) and to records of earlier fills that got no answer, never to the
  scanned directories. A fast-path hit writes nothing to the ledger.
- A fill that cannot finish, because a service is down, a server has not scanned yet, or the
  matcher is waiting on another source, writes a record that the next scan covering its title
  works and the answer deletes.
- A scan over selected paths reads nothing outside them, from any media server, media manager,
  or metadata provider, in any pass, and moves no bookmark that stands for more than its own
  titles, except that it reads each library whose every path it holds as a scan of every library
  does. Hand scan work to a server, a manager, a provider, or the change feed only through the
  scan's `ScanFence` or a `ScanPaths` it selected, never as plain paths, and build a fence over
  selected paths only in scan code. Enforced: `ScanWorkStaysInsideItsPathsRule`,
  `ScopedScanStaysInsideItsPathsTest`. See LIBRARY_SCAN_CONTRACT.md "A scan over selected paths
  stays inside them".
- Only the `force*` gates ask a source again about what it answered, which is what makes
  [Scan & Update](../site/content/manual/system-tasks/scan-update.md) the refresh. Adding
  library-wide work behind a `populate*` gate is the violation.
- An empty scope skips the work and never a planned phase bracket. The runtime `ScanPlan`
  predicts phases from the gates plus usable connection availability. A connected phase
  missing its `beginPhase()` and `endPhase()` pair strands the bar short of 100%, and an
  unavailable provider is omitted from both the plan and the execution.

The tell for a violation is a query scoped to the scanned directories rather than to what
changed. `findTitlesNeedingSync($dir)` reads like "titles that need work here", but a title
that can never sync stays in its result set permanently, so it means "every title that has
ever failed, again, every run". On a library of 136,000 files with no changes, a scan then
takes about 10 minutes instead of about 12 seconds.

Enforced: `ScanEnrichmentRunnerTest`, `LidarrArtistResolverTest`. Full rationale, the measured
breakdown, and the "am I allowed to add this?" checklist:
[`LIBRARY_SCAN_CONTRACT.md`](./LIBRARY_SCAN_CONTRACT.md). Read it before adding work to the
scan path.

---

## Dependency Injection (PHP-DI)

- Never write `new ClassName()` for anything with injectable dependencies, and use
  constructor injection through the container. `new` is fine for a value, meaning a class
  whose instance properties are all readonly and whose class-typed constructor parameters
  are values too, and for an enum or an engine object such as `SQLite3`. An interface or a
  class holding mutable state is a service. Enforced: `NoNewOfInjectableClassRule`, with
  `*Factory` classes and the composition code allowlisted, because building products is
  their job.
- `Bootstrap` is the composition root, and only the entry-point scripts (`bin/*.php`,
  `web/index.php`) and `WebKernel` may touch it. Anywhere else it is a service locator.
  Enforced: `NoBootstrapUsageOutsideEntrypointRule`.
- Definitions live in per-domain providers (`App\Kernel\Definitions\*Definitions`), grouped
  mechanically by the defined class's top-level namespace. Prefer autowiring, meaning no entry
  at all, and write an explicit entry only for a scalar, an interface choice, a
  factory-produced value, or a deliberate singleton memo. Write that as
  `X::class => DI\autowire()` rather than a constructor-mirror closure. Never memoize
  `definitions()`, because the closures carry `static` singleton memos that have to be fresh
  per container build. `__DIR__` in a moved closure resolves to the new file, so verify a
  path-derived definition in the browser. Enforced: `DefinitionProvidersTest` for the committed
  key fixture and the absence of duplicate keys, and `ContainerDefinitionsResolveTest`.
- A factory is stateless with explicit dependencies. Collaborators are injected
  `private readonly`, and a per-call value is a `create*()` argument rather than `set*()`
  state. Never inject the container (`NoServiceLocatorInjectionRule`). The one exception,
  runtime class resolution from a registry, holds PSR-11, is confined to one adapter, and is
  added to the rule's allowlist with a comment rather than an inline ignore.
- A task is a thin wrapper that injects the core service and delegates to it.

---

## Frontend: HTMX and Mercure first

- Default to HTMX for data loading, forms, and partial refreshes, and prefer a server-rendered
  HTML partial over JSON with client-side rendering. Ask whether HTMX can do this before
  writing JS.
- Nothing polls, and Mercure pushes instead. There are three sanctioned exceptions:
  1. The hub-down fallback, a slow poll gated on `isMercureLive()` being false, as in
     `media-table-scan.js` and `task-monitor.js`. A new fallback follows that pattern and
     never polls while push is delivering.
  2. The log tail (`log-tail.js`, driven by `settings-logs.js` and `task-log.js`), which
     polls while Follow is on and the tab is visible, stops on a 404, and backs off on errors. The data it follows
     is the log itself, and `MercurePublisher` logs its own failures, so a push per append
     would be a feedback loop. Do not turn it into a push.
  3. The memory panel (`widgets.js`), which refreshes every 5 seconds while it is open and
     the tab is visible. The topbar figure arrives through Mercure when the total moves by
     1 MB, and a push for the full breakdown would cost a producer running while nobody
     looks, so a closed panel costs nothing.
- JS is reserved for what HTMX/Mercure can't do (column-resize math, virtual scroll,
  range-select, modal lifecycle).
- An HTMX response handler acts only on the request its own element issued. Lifecycle
  events bubble, and `hx-target`/`hx-indicator` are inherited, so a handler on a form or a
  modal hears every `hx-*` element nested inside it. Ask `isOwnHtmxRequest(elt, event)`
  (`app/htmx-origin`, the single authority) before settling anything. Skipping it never
  errors, and acts on someone else's response instead, such as a dialog closing on its own
  live validation probe. A modal form's save goes through the `settings.settle-modal-form`
  action (`app/settings-editor-core`), never a hand-rolled response handler, and
  `tests/js/settings-modal-lifecycle-contract.test.js` fails the build on both. When a
  nested control must not inherit the form's own wiring, say so with `hx-disinherit`.
- Escape belongs to `app/escape-layers`, the single authority. A surface Escape backs out
  of, such as a modal, a popover, a menu, an inline edit, or the detail panel, calls
  `pushLayer({element, dismiss, returnFocus})` when it opens and releases the layer in the
  one function that closes it. One `window` capture listener closes the topmost layer and
  consumes the press, so a module never listens for the key, never checks whether a confirm
  dialog is up and never stops propagation to protect the surface underneath. A layer whose
  close asks first, as a discard prompt does, keeps its layer until it really closes. A state
  of the page such as quick select mode is a `background` layer, under every surface, and a
  surface nobody asked for, such as a hover tooltip, is `passive` and never takes the press.
  A test of a layer presses the key on the focused element with a competing `document`
  listener in each phase, because an isolated test passes while the real page fails.
  `tests/js/escape-ownership-contract.test.js` fails the build on any other module that
  names the key.
- A control's behavior is never an `on*=` or an `hx-on` attribute. Both are refused by the
  Content Security Policy, and the grants that would admit them admit an injected script too.
  Give the control `data-action="namespace.verb"` and register the behavior with
  `registerActions()` in the module that owns the partial. `app/actions` has the attribute
  per event, and the action reads what it needs off the element through `data-*` rather than
  from arguments in markup. `ViewsCarryTheCspNonceTest` fails the build on an attribute and
  `ViewActionsAreRegisteredTest` on a name nobody registered, which is the failure worth
  catching: an unregistered action renders, takes the click, and does nothing.
- A partial never carries an executable inline `<script>`, whatever nonce it is given. The
  nonce is minted per request and the page's policy names the one that page was served with,
  so a script inside a partial fetched later carries one the policy has never heard of and is
  refused. Put the code in the module that owns the partial and start it with a
  `data-on-mount` action. A `type="application/json"` data block is fine, because the browser
  never runs one. Read it with `JSON.parse(element.textContent)`. A page or a layout may
  carry an inline script, because it is rendered as one document with its own nonce.
  `ViewsCarryTheCspNonceTest` enforces the split.
- The same holds for HTML a controller builds. A response is not a document, so the policy
  refuses a script in it as it refuses a partial's, and the request still reports success.
  Send the value as data on an element swapped out of band, and let the module that owns it
  apply it, the way `#settings-applied-theme` and `app/theme-switch` carry the theme.
  Enforced: `ResponsesCarryNoInlineScriptTest` (tokenizes the PHP outside `src/Web/Views`).
- An `hx-include` names a container, never a bare input. htmx resolves the selector against
  the whole document rather than the element's subtree, so `input[name='page_size']` also matches
  the identically-named input on the page behind an open modal or in another swapped-in
  partial, and the request goes out carrying the parameter twice, reading correctly only by
  the accident of which duplicate the parser keeps. Scope it, as in
  `#tmr-per-page-combo input[name='page_size']`. Every comma-separated component starts with
  an ID, a class, or one of htmx's element-relative keywords
  (`closest`/`find`/`next`/`previous`/`this`), and an attribute selector may follow an
  anchor as a descendant but never lead. Prefer naming the bar itself and letting htmx
  collect what is inside it, because a list of siblings by ID has to grow with every new
  filter, and a forgotten one drops that filter from the request.
  Enforced: `HxIncludeMustTargetAContainerTest` (scans the view sources).

### JavaScript structure (when you must write JS)

JS is native ES modules under `web/assets/js/app/`, loaded through the PHP-generated import
map in `layout.php`, each URL stamped with a hash of its file's bytes by `AssetVersionStamp`, so
an update makes a browser fetch only the files that changed. There is no bundler and no build
step. `MediaPageRequestBudgetTest` holds the files a page fetches before it runs to a budget.

- One concern per module, named for its domain, and never a catch-all file. Length is a
  prompt to look for a second concern rather than a limit. A module past about 600 lines
  is checked for one, and a module whose single concern is large stays whole.
- `import` and `export` only, with no implicit global. Only `main.js` publishes the
  `window.mediaUi` bridge, and a module keeps its own functions in module scope rather than
  on `window`. The other `window` globals are diagnostics hooks (`mediaUiDiagnostics`,
  `mediaUiLiveLogs`, `mediaUiTablePerf`), the `appState` handle, and the fetch guard, and a
  new one needs the same kind of reason. There are no circular imports, and a shared piece goes
  in a base module. A module whose actions need two others that cannot import each other gets
  an `*-actions.js` of its own, which is what `builder-actions.js` and
  `task-monitor-actions.js` are.
- The CSRF token is read through `csrfToken()` in `app/csrf`, which looks in appState, then
  `window.mediaUiBootstrap`, then the `<meta name="csrf-token">` tag. A form POST goes
  through its `postForm()`, and any other request (a JSON body, another method, an upload
  chunk) takes its header from `csrfHeaders()`. `parseBootstrap()` alone prefers a newly
  delivered bootstrap token over appState, because that is how a fresh token replaces a
  stale one. A request refused for a stale token is renewed and sent again once by
  `app/csrf-recovery`, so a call site handles no `csrf` refusal of its own, and a new copy of
  the token is written through `applyCsrfToken()`.
  Enforced: `tabularr/no-direct-csrf`, with RuleTester cases in
  `tests/js/eslint-no-direct-csrf.test.js`.
- A dialog or a request that carries a selection of IDs sends them in a POST body, never in its
  address, because an address past about 20 KB is refused with `431`. An HTMX form or request
  that may carry more than 1,000 fields takes `hx-ext="json-body"`, from `app/htmx-json-body`,
  which sends its fields as JSON in the shape PHP parses a form into, because PHP keeps only the
  first 1,000 fields of a form post. `loadCtxDialog()` posts a dialog's selection to the dialog's
  `/open` route this way, and its server side is `Router::getWithPostedQuery()`.
- An answer that names the files, folders, or titles a selection acted on carries them in its
  body and never in a header, because a proxy in front of Tabularr refuses an answer whose
  headers pass its buffer, from about 50 files behind nginx with its default buffer, and a
  browser refuses one past 256 KB. `JsonResponseHeader::withRowsInBody()` writes such an answer:
  its `HX-Trigger-After-Swap` names the event with only what does not grow with the rows, such
  as the job ID and a count, its body holds the lists as JSON keyed by event, and its
  `X-Trigger-Body` header names those events. `app/htmx-json-body` adds the rows to each
  event's detail before any listener reads it and swaps nothing from the body, and a caller
  that posts with `fetch` reads them with `detailWithRows()`. Bulk Rename, Move to Folder, Move
  to Trash, and the save of Metadata Choices answer this way.
- A JSON request goes through `requestJson()` from `app/json-request`, which never throws. It
  answers `{ok, data, message, status}`, with the endpoint's payload on success. A non-2xx, a
  body that is not JSON, `{ok: false}` and a network failure all answer `ok: false`, the message
  `extractErrorMessage()` reads and the HTTP status, or 0 when no response came. A failure keeps
  any parsed body in `data`, so a site with its own fallback text passes `data` and that text
  to `extractErrorMessage()`. A request that needs the raw response, such as a stream or an
  HTML swap, is on the rule's function allowlist with its reason.
  Enforced: `tabularr/no-response-json`, with RuleTester cases in
  `tests/js/eslint-no-response-json.test.js`.
- A read of Tabularr's own data goes past the browser's HTTP cache, because Chrome lets tabs that
  ask for one address at the same moment ask one after another, each waiting for the tab before it
  to have its answer headers, and Tabularr never lets a browser keep these answers anyway.
  `requestJson()` reads with the cache mode `no-store` unless its caller names a mode, and every
  GET HTMX sends carries the `Cache-Control: no-cache` request header, both from
  `app/fresh-requests`. A read of media, artwork, or icons keeps the default mode, because those
  answers are kept on purpose. Held by `tests/js/fresh-requests.test.js`.
- DOM IDs and selectors come from the `dom.js` registry, and Mercure event and topic names
  from `window.mediaUiBootstrap.mercure`, and neither is re-declared in JS.
- Page identity is `<body data-page="...">` from `$activeNav`. A module registers its init
  through `registerPageInit("page", fn)` in `page-init.js`, and a page guard derives from
  `getPageId()` rather than from element sniffing.
- A menu or a popover opens through `openMenu()` from `app/menu-controller`, the single
  authority, and releases the handle in the one function that closes it. Opening one closes
  every other open menu except the one it opens from, and one `window` capture listener closes
  a menu on a click outside it and its anchor, so a trigger that stops its click hides nothing.
  The controller pushes the menu's escape layer itself. A click in a dialog raised over the
  menu, such as a confirm one of its items asks, is not outside it.
  `tests/js/menu-controller-contract.test.js` fails the build on any other module that asks
  `isOutsideClick()` without a listed reason.
- A surface that is not a menu and closes on a click outside it asks `isOutsideClick()` from
  `app/outside-click` rather than testing the click target. A drag that selects text inside a
  popover and releases past its edge fires its click outside, and only the recorded press
  tells the two apart. A modal backdrop keeps its own rule, that the press and the click both
  hit the backdrop.
- A new module is registered in both `layout.php`'s import map, where `$mods` is hardcoded,
  and `main.js`. The Vitest alias resolves either way, so only a live page load proves
  registration.

The module catalog is the directory itself (a copied list goes stale).

#### A value interpolated into HTML is escaped, or its name says it is HTML

PHP delivery code escapes scalar or null text with
`App\Web\Presenters\ViewEscape::escape()`, and a count with
`ViewEscape::escape(CountFormatter::format($count))`. A byte that is not UTF-8 becomes U+FFFD. A
path the page sends back goes through `ViewEscape::path()`, which is empty for one that is not
UTF-8, because U+FFFD in it would name another file. A JSON value in a double-quoted attribute goes through `ViewEscape::jsonAttribute()`, which
encodes through `Json::encodeValue()` with the attribute's flags and replaces invalid UTF-8
with U+FFFD. A value JSON cannot hold writes an error through `BootError`, because a view has
no injected logger, and the attribute holds `null`. Three subtitle partials keep a raw
`htmlspecialchars()` with `ENT_SUBSTITUTE`, because they replace invalid bytes in text.
`ViewsUseViewEscapeTest` pins those calls and refuses any other raw call in a view or a
presenter. It also inspects every other PHP file under `src/`, with call-pinned exceptions
for the helper, those subtitle boundaries, MediaInfo XML attributes, and `DateFormatter::eventHtml()`.
The date formatter owns its event HTML API in Foundation and cannot import a delivery presenter.
`ViewEchoesAreEscapedOrDocumentedTest` counts both helper methods as escaped.
It reports a direct `jsonAttribute()` echo outside double-quoted attributes when adjacent literal markup establishes the context.

JSON data blocks use `ViewEscape::jsonElement()`, and executable inline script values use
`ViewEscape::jsonScript()`. Both enforce hex flags that keep strings from closing the element.
`ViewsUseViewEscapeTest` rejects raw `json_encode()` calls in views, with call-pinned exceptions
that each require a reason.

Web code calls `ViewEscape::escape()` directly. `ViewsUseViewEscapeTest` also rejects a view
closure whose body only calls that method, and a method or closure elsewhere in Web whose body
only forwards its argument to it, with a reason required for each exception.

The server renders this app's HTML. Where a module builds markup instead, it does so by
assigning a template literal to `innerHTML` or `outerHTML` or by handing one to
`insertAdjacentHTML`, and every `${…}` in one of those is parsed as markup. A value that came
from a response or out of the DOM and arrived there unescaped is stored XSS in one step.

So a value at one of those sinks is one of:

- `escapeHtml(value)`, from `app/core`.
- a call to a function whose name ends in `Html`, which is what a function returning built
  markup is called here: `iconHtml`, `tagChipHtml`, `stepsHtml`.
- a value whose name ends in `Html`, for the same reason: `warningHtml`, `state.bodyHtml`.
- a value whose type cannot carry markup, such as a row index.

The naming half is worth more than the escaping half, because it is what lets a reader of the
interpolation see that a value is markup without following it to where it was built.

Better than either is not building markup at all. When a color changes, `style-builder.js`
sets `.style.color` on the symbol span rather than writing the color into a `style=`
attribute, which puts the value somewhere it can never be parsed as markup.

Enforced by `tabularr/no-unescaped-html-interpolation`, in `tools/eslint-rules/`, with
its fixtures in `tests/js/eslint-no-unescaped-html-interpolation.test.js`. It reads types
where the parser has them, which is what clears a row index without an escaper that would say
something untrue about where the value came from, and it keeps reporting where it has none.

It sees one template literal at a time, so a helper that builds markup out of its own
arguments is trusted on its name. That is the limit of the rule and the reason the convention
is the rule's larger half: a function called `*Html` is asserting that it escapes what it
interpolates.

#### A native title is only for a clipped value, set through one helper

Help, meaning the prose that says what a control does, is a `data-tooltip`, or a `data-help`
popover when it runs longer than a sentence, because the browser shows a native `title` late,
in its own font, on one unstyled line, and never on a keyboard focus. A native `title` is only
for a value a reader sees clipped, such as a long file name in a narrow cell, and it is set in
one way, which marks the element with `data-title-value`:

- A view or a presenter writes `ValueTitle::attribute($value)`, or `ValueTitle::attributes()`
  for a presenter that takes its attributes as an array.
- A script calls `setValueTitle(element, value)`, `setValueTitleWhenClipped(element)`, or
  interpolates `valueTitleHtml(value)`, from `app/value-title`.

The guards read where a title is set and never what it says, so none of them knows a message:

| Guard | What it reads |
|---|---|
| `tabularr/no-native-title`, in `tools/eslint-rules/`, fixtures in `tests/js/eslint-no-native-title.test.js` | Every script under `web/assets/js`: a `title=` in a string or a template, a write to an element's `title`, `setAttribute("title")`, an object with a `title` key that `Object.assign` copies onto an element, and a hand-written `data-title-value` |
| `NativeTitleGuardTest`, through `NativeTitleScanner` | Every PHP file under `src/Web` and every other PHP file that escapes markup: a `title=` between PHP blocks or in a PHP string, a `'title'` key in an attribute array, and a hand-written `data-title-value` |
| `tests/js/setup.js` | Fails a Vitest test whose document ends with a title that carries no mark |
| `CheckedViewRenderer` | Fails a PHP test whose rendered view carries a title without the mark, and `ViewTestsRenderThroughTheCheckTest` holds every test to it |
| `watchNativeTitles` in `app/tooltip` | With `development_mode` on, logs a console error for each unmarked title the page draws and records a warning the Events page lists |

The last three exist for a title built at run time from a server message or a provider's
text, which no source scan can read. An SVG `<title>` is an element rather than an attribute,
and every guard passes it.

### The browser floor

The web UI needs Chrome or Edge 123, Firefox 128, or Safari 17, or a later version. On an
iPhone or an iPad, Safari's version is the iOS or iPadOS version, so the floor there is 17.
Every feature the app's CSS, JavaScript, and markup use is in all four from there, or has a
fallback. `tools/browser-floor.json` holds the versions and the fallbacks, and
`App\Web\Config\BrowserFloor` holds the versions for the pages.

A browser below the floor gets a message on every full page, drawn by
`partials/old-browser.php` from its `User-Agent`. The message is a `<details>` in the system's
colors, because such a browser may read no stylesheet and run no script.

Far below that floor Tabularr arrives unstyled. The stylesheets are
pulled in as `@import url(…) layer(name)` rather than `<link>`, because `<link>` has no
layer attribute in any shipping browser and an unlayered sheet would outrank every layered
one. A browser that does not understand `layer()` treats every one of those imports as an
invalid at-rule and discards the lot, so the failure is total rather than partial and looks
like a broken asset path. Measured on Edge 92: raw HTML, no CSS at all, while a current
browser on the same machine and the same server rendered it correctly. Check the browser
version before investigating the server.

Chrome's number is the newest first version, in MDN's browser compatibility data, of any
feature the CSS uses. Firefox's and Safari's are the highest of a feature whose absence breaks
the UI.

| Feature | Chrome and Edge | Firefox | Safari | What a browser without it shows |
|---|---|---|---|---|
| A working `Document.parseHTMLUnsafe()`, which htmx calls whenever it exists | Any | 128 | Any | Every htmx swap failing, because Firefox 123 to 127 has one that throws |
| Relative colors, such as `oklch(from var(--accent) l c h)` | 122 | 128 | 16.4 | Accent and status text in the plain text color, and no fill on a primary button's hover or a tag chip |
| `scrollbar-color` and `scrollbar-width` | 121 | 64 | 18.2 | Scrollbars in the browser's own look |
| `field-sizing: content` | 123 | 152 | 26.2 | Fixed-size fields where the field would grow with its text |
| `grid-template-columns: subgrid` | 117 | 71 | 16 | Staged Files and task monitor rows stacked in one column |
| The Popover API, which `combobox.js` calls without a test | 114 | 125 | 17 | A dropdown that throws instead of opening |
| The import map in `layout.php` | 89 | 108 | 16.4 | No app script, because no `app/` specifier resolves |
| Lookbehind in a regular expression literal | 62 | 78 | 16.4 | No app script, because the module fails to parse |

A feature above the floor takes a fallback, and its line in `tools/browser-floor.json` says what
a browser without it shows. A script tests for the feature first, as `media-grid.js` tests
`requestIdleCallback`. A stylesheet states the older value first or a `-webkit-` twin, or puts
the rule under `@supports`. With no fallback, the feature raises the floor here, in
`BrowserFloor`, in that file, in `README.md`, and on the website's Your first hour page, in the
same branch.

A browser of the floor can also have a feature and draw it wrong. `tools/browser-floor.json` lists
each such fault found, and the styles the app takes back from a browser of its own.

| Fault | Where | Written instead |
|---|---|---|
| `replaceChildren()` given one fragment shows nothing | Safari 17.0 | The fragment's `childNodes`, spread |
| A mix in oklch with `transparent` or a gray turns to another hue | Safari 17, and Chrome 123 for a gray | A mix in oklab, which is the same color in today's browsers |
| A mix in oklab or sRGB reads a hue of `none` as a lack of blue | Chrome 123 | The ground's `-mix` token, whose hue is a number |
| A `<summary>` laid out as a flex or grid box keeps its triangle | Safari | `::-webkit-details-marker { display: none; }` on one of its classes |
| A flex or grid `<button>` does not stretch its content | Safari 17, Chrome 123 | `button { align-items: normal; }` in `base.css` |
| A search field has the system's box and ring under the app's | WebKit on Linux | `input[type="search"] { appearance: none; }` in `base.css` |
| The thumb of a long list is a sliver | Safari before 18.2 | A `min-height` on `::-webkit-scrollbar-thumb` in `base.css` |
| A placeholder is faded | Firefox | `::placeholder { opacity: 1; }` in `base.css` |

Enforced: `browser-floor.test.js`, which reads every stylesheet, module, and view against MDN's
data and the faults through `tools/browser-floor.mjs`, and `BrowserFloorTest`, which holds the
places that state the versions to one another. Neither reads a vendored library, a color a script
writes, or the website. No guard sees a fault nobody has measured, so a change to the floor is
looked at in the floor's own browsers.

`user-select` and `backdrop-filter` carry their `-webkit-` twin first, because Safari reads
`user-select` by that name alone until 27.3 and `backdrop-filter` until 18. Stylelint's
`property-no-vendor-prefix` allows these two prefixes and no others.

A hue a relative color adds to has a twin in degrees under `@supports not`, because Safari 17
takes the hue as an angle. The series colors in `tokens.css` are the one use. A product, such as
`calc(h * 1)`, needs none.

A module imports data from another module, never a JSON file `with {type: "json"}`. Import
attributes need Firefox 138 and Safari 17.2. `app/css-named-colors` exports its palette as a
JSON object, which `CssNamedColor` reads on the server.
Enforced: `ImportMapCoversEveryModuleTest`.

---

## Tabularr draws its own menus

Every menu and picker a person opens is one Tabularr draws. A view, a presenter, or a script
never renders a `<select>`, a `<datalist>`, or an `<input>` of type `date`, `time`,
`datetime-local`, `month`, `week`, or `color`, and a script never creates one with
`createElement()` or turns an input into one by its `type`. The browser or the operating system
draws the menu or the picker of each, so it does not match the app, it looks different in each
browser and in the desktop app, where the operating system draws it, and it cannot be styled or
placed, so it opens over the control it belongs to or off the edge of a dialog.

- A list a person picks from is the combo box. A view draws it with `ComboField::html()`, whose
  host `initComboboxAuto()` builds, and a script with `createComboBox()` from `app/combobox`. A
  combo box with a `name` posts its value through a hidden input of that name, as the select did,
  and its `form` option names a form it stands outside of. One with no name and `changeEvent`
  fires `change` on its host, so a `data-action-change` there answers a pick. A list that can be
  long, such as languages, files, or episodes, takes the search box with `searchable`.
- Suggestions under a text field are a combo box with `allowFreeText`, never a `<datalist>`.
- A date or a time is the date field. A view draws it with `DateField::html()`, and a script with
  `dateFieldHtml()` from `app/date-field`. Its text box posts the value a native field posts, its
  button opens Tabularr's calendar or list of times, and its frame carries the limits, `data-min`,
  `data-max`, and `data-step`, which a typed value is checked against.
- Code reads a combo box's value with `getComboboxFromElement(host).getValue()` and answers a pick
  with its `subscribe()` or the `change` its hidden input fires, never with a select's `options`.

The [Combobox](STYLE_GUIDELINES.md#combobox) and [Date field](STYLE_GUIDELINES.md#date-field)
entries of the style guide show each look.
Enforced: `NoBrowserDrawnMenusTest` (scans `src/Web/Views`, `src/Web/Presenters`, and
`web/assets/js/app`).

---

## The page stays where the person left it

Tabularr behaves as a desktop app rather than a website, so the page stays where the person
left it. An action draws again only what it changed, nothing leaves the page unless its name
says it goes somewhere, and nothing reloads the page unless the whole app changed under it.
The rule has six parts, and every change a person can see in the web UI keeps all of them.

1. An action never reloads the page or goes to another page. Only a control whose name says it
   goes somewhere, such as Open, Go to, or a link, navigates. After Save, Set, Hide, Delete,
   Run, or any other action, only what changed is drawn again, such as the row, the card, or the
   count. A page that offers no partial for the region an action changed draws that region again
   from a fresh render of itself through `refreshRegion()` in `app/region-refresh`, which
   patches it in place.
2. A dialog closes back to the same page with the same scroll position, open folds, filter, page
   number, and selection, and the focus returns to what opened it, or to its nearest neighbor
   when that left. `app/modal-focus` returns the focus to the opener, to the button of the menu
   when the opener was a row of a menu that has closed, which names the menu in `aria-controls`,
   and when the dialog's action took the opener away, such as a Delete in a row's menu, to the opener's nearest
   neighbor still on the page: the next row of its list, else the previous one, else the list's
   container, which `app/focus-place` finds. A dialog that closes under another one, such as a
   group's dialog under its Delete confirm, hands its opener to the one over it, so the focus
   goes where the first dialog would have sent it. `app/live-morph` does the same when the refresh
   that takes the opener lands after the dialog closed, and gives the focus to the region's first
   control when the opener sat in no list, so a caller never moves the focus itself.
3. A live update patches the page in place and never swaps a whole list, so open folds, menus,
   a playing video, typed text, a text selection, and the scroll position survive it. A region
   that a live event or an action refreshes carries `data-live-morph`, which `app/live-morph`
   answers with `app/dom-morph`, together with the out-of-band parts of its answer, and
   MERCURE_HTMX.md "Architecture" has the mechanics.
4. An item that leaves its view, because it was hidden, deleted, or moved to another group,
   leaves where it was. The rest does not jump to the top, and the page refills from below. When
   the view was the item itself, such as the pane of a group that was deleted, the view shows its
   nearest neighbor, such as Ungrouped, where the group's tags went.
5. The answer to a click, such as an Undo, a result, or an error toast, shows at or near what was
   clicked. `app/toast` places a toast beside the element the person last pressed, so a caller
   names an anchor only when that element left.
6. A full reload or a redirect happens only when the whole app changed under the page, which is
   a sign-in or a sign-out, a restore, a migration, the server back after a restart or an update,
   the Desktop switching servers, a settings import, and the browser's Back restoring a page from
   its cache. Each such place is an entry of one allowlist, with its reason.

Enforced: `PageStaysInPlaceTest`. It fails on every `location.reload()`, `location.assign()`,
`location.replace()`, assignment to `location` or `location.href`, `<meta http-equiv="refresh">`,
and `HX-Refresh`, `HX-Redirect`, or `HX-Location` header in `web/assets/js` and `src` that its
allowlist does not name. Each entry gives its reason and one of three kinds, which are the whole
app changed, a control whose name says it goes somewhere, and a download, whose address the
browser saves while the page stays. The test also fails on a region that an action or a live
update refreshes and whose swapped element carries no `data-live-morph`, unless its allowlist
names the file with the reason the region holds nothing a person could lose. Such a region is an
element whose `hx-trigger` names an event other than the person's own input on it and the page's
`load`, such as `refresh`, a `*-refresh` event an action fires, an event `from:body`, or a
trigger the view builds in code, and its swapped element is the one its `hx-target` names when
the view holds it. A list in such a region gives each row an ID, so a patch pairs the rows that
stayed and draws again only the ones that changed, and the test fails on a row of a listed
patched list that carries no ID. A refreshed region names its own target with
`hx-target="this"` and `hx-disinherit="hx-target"`, because a region without one takes the
target an ancestor names, and inside a settings form that sends each refresh into the form's
save status, so the test fails on a refreshed region that names none. A live update that a script draws
without HTMX, as the task monitor's pull does, is outside the test, so it is held to part 3 by
review and by its own tests.

---

## Displaying dates & times — `DateFormatter` is the single authority

Every user-visible date/time goes through `App\Core\Utils\DateFormatter` (configured from
`general.date_format` + `general.timezone`). Views use the `$dateFormatter` template global,
which `WebRuntimeBootstrapper::beginRequest()` rebuilds from each request's `Accept-Language`
through `DateFormatterFactory::forBrowser()`. Everything else injects `DateFormatterFactory`
and calls `create()` per use, for the fixed forms such as `absolute()` and `periodLabel()`. A
time in `event()` form is written for one response, so it goes through the template global.
Never construct one directly, and never cache an instance on a long-lived object, because it
can carry one browser's language.

A call site names its intent rather than a format:

- `eventHtml()` for an event timestamp in a view. Its `<time>` element is already escaped, so
  it is echoed as it is and never through `ViewEscape::escape()`. `event()` is the same text
  without the element.
- `absolute()` for an absolute time in the configured timezone.
- `logLine()` for a log line, in the configured timezone with an explicit offset and never
  forced to UTC.
- `styled()` for a media table column's own date style.
- `periodLabel()` for a chart bucket.
- `calendarPeriod()` for a library growth period, cut in UTC.
- `isoDay()` for a day a source dates something with, such as the day a media server dates an
  episode, as `YYYY-MM-DD` in a CSV file, whether the source stored the day or its midnight.

- Never `date()`/`gmdate()`/`strftime()` or hand-rolled "N minutes ago" in `App\Web\Views` /
  `App\Web\Presenters`; never echo a raw DB datetime. Enforced: `DateDisplayMustUseFormatterRule`.
- A duration or an ETA is a span rather than a date, and goes through `DurationFormatter`,
  which [Displaying spans of time](#displaying-spans-of-time--durationformatter-is-the-single-authority) covers.
- JS never formats an event timestamp, because a date arrives pre-rendered in an HTMX
  fragment.
- Machine-facing output (JSON APIs, exports, filenames) uses explicit UTC (`gmdate(DATE_ATOM)`)
  and is out of scope.

---

## Displaying spans of time — `DurationFormatter` is the single authority

Every span of time a person reads goes through `App\Core\Utils\DurationFormatter` on the server
and `app/count-formatter` in the browser, which write the same text for the same span. Both
test suites read `tests/Fixtures/duration-formats.json`. A call site names the kind of span
rather than a format:

- `elapsed()` and `elapsedMs()` for how long a run or a stage took, as "45s", "3m 7s", or
  "1h 05m", and `remaining()` for the rough time a run has left, as "~3m left".
- `runtime()` for the length of a movie or an episode, as "57m", "2h", or "1h 02m".
- `position()` and `positionTenths()` for a place in a media file as a player shows it, as
  "22:31" or "1:02:03". `PlaybackClock`, which script tasks call, writes through it.
- `styled()` for a media table column's own style, such as the Duration column's HH:MM:SS.
- `alertLabel()` and `alertLabelCoarse()` for a span in an alert label of New Subtitles.
- `words()`, `measuredWords()`, and `waitingWords()` for a span in a sentence or a log line, as
  "1 minute 10 seconds".

The minutes after an hour always have two digits, because a span that long stands in rows a
person compares, and "1h 4m" next to "1h 12m" misreads at a glance.

- No clock `sprintf` pattern and no unit after arithmetic on 60 or 3600 in `src/` outside
  `DurationFormatter`. A time a file format dictates, such as a subtitle cue's `00:01:02,345` or a
  chapter's `00:01:02.000000000`, and a time of the day are their own, and the rule lists each
  class that writes one. Enforced: `DurationTextMustUseFormatterRule`, and in JavaScript
  `tests/js/duration-ownership.test.js`.
- `DateFormatter` keeps the ages of instants, such as "5 minutes ago" and the compact "5h".

---

## File types a feature takes — `VideoContainers` and `SubtitleFormat`

`App\MediaProcessing\Formats\VideoContainers` names the video containers each feature takes, one
list per feature: Edit Tracks, a rewrite of the tracks, Embed Subtitles, a blank forced track,
Extract Subtitles, and the preview. The capability methods of
`App\MediaProcessing\Subtitles\Inventory\SubtitleFormat`, such as `canRetime()`, `canClean()`,
`canEmbed()`, and `convertsTo()`, name the subtitle formats each feature reads. Every gate, every
page's offer, and every refusal reads them, so a page offers a feature for exactly the files its
task takes, and the browser reads the preview's lists from the page, which
`PreviewableMedia::forBrowser()` writes.

- A list says what Tabularr's own tool path does with the type, checked on real files with the
  tools a feature runs. A type a tool handles that no feature offers yet is named on its list's
  docblock, because offering it widens what a task does, which is a decision of its own.
- A task's default, a value under `include_extensions` or `exclude_extensions` or a `DEFAULT_`
  constant, is an option a person changes. It names a catalog list when it is one, and it never
  widens what a task does by default.
- No hand-written list in `src/` of containers with `mkv`, or of subtitle formats of two
  families, outside the catalogs. A list of one family, such as the MP4 family that says which
  muxer writes a file, answers another question. Enforced: `FileFormatListMustUseCatalogRule`,
  whose `OTHER_QUESTIONS` names each class that keeps a list for another question.

---

## Episode codes — `EpisodeCode` is the single authority

`App\Core\Utils\EpisodeCode` writes the code a person reads for an episode, "S01E02", a run of
episodes, "S01E01-E02", a season, "S01", a special, "S00E05", and an absolute number, "#12", and
the media table's Episode column writes each of its styles through `styled()`. Every text
that names the episodes of a file writes them through `ofFile()`, so a double episode reads one way
everywhere, and a file whose episodes do not follow one another or belong to two seasons names each
of them, as "S02E18, E20" and "S01E24, S02E01". `app/episode-ordinal` writes the standard code in the
browser, and both test suites read `tests/Fixtures/episode-codes.json`.

- A code another program reads is that program's format and a named method of `EpisodeCode`
  with the program it serves, such as `plexmatch()` for a `.plexmatch` line, so a change to
  how Tabularr shows a code never changes what that program reads.
- No `sprintf` pattern such as `S%02dE%02d` and no padded number after a literal `S` or `E` in
  `src/` outside `EpisodeCode`. Reading a code out of a name is `EpisodeParser`'s job, and its
  own lines are exempt. Enforced: `EpisodeCodeMustUseAuthorityRule`.

---

## Displaying sizes — `ByteFormatter` is the single authority

Every byte count a person reads goes through `App\Core\Utils\ByteFormatter` on the server and
`app/byte-formatter` in the browser, which write the same text for the same number: "512 B",
"1.50 KB", "3.20 GB". Views use the `$byteFormatter` template global. `formatRounded()` is the
whole-unit size for a stat tile, and `formatStaged()` the Staged Files page's size difference.
Both test suites read `tests/Fixtures/byte-formats.json`, so the two languages cannot drift.

- No size is built from 1024 math and a unit literal anywhere else. Enforced:
  `DisplaySizeOwnershipTest` and `tests/js/display-size-ownership.test.js`.
- A memory figure (`memory_get_usage()`, a memory limit, an ini value) is not a file size and
  keeps its own MB integer.

---

## Video resolutions — `VideoResolution` is the single authority

`App\MediaInfo\VideoResolution` turns a video's width and height into the resolution label a
person reads, such as 480p, 540p, 1080p, or 4K, and every place that shows one asks it: the
Resolution column with its filters and styles, track titles, the track editor, the statistics,
and Rename from MediaInfo. Its rule is total, so every size has a label. It counts a picture's
lines from both sides, the height or the width a 16:9 frame of that height would have, and takes
the nearest label, so a cropped 1920x804 is 1080p and a square-pixel DVD encode of 720x540 is
480p, or 576p when its frame rate says PAL. `label()` is the PHP form and `labelSql()` the SQL
form, and a test proves the two equal over a grid of sizes.

- The size it reads is the main video stream's, which `App\MediaInfo\MainVideoStream` picks, so
  a cover image stored as a video track is never read as the video. A query over
  `mediainfo_video_tracks` that shows a video's values adds
  `MediaColumnReferenceCatalog::trackRowCondition()` or `MainVideoStream::sqlCondition()`.
- Nothing else maps a width or a height to a label. Enforced:
  `ResolutionLabelsComeFromTheAuthorityTest`.
- Where Tabularr writes a name Sonarr or Radarr reads, the quality token in it follows their own
  rule, which `App\MediaInfo\ServarrQuality` ports from their source. It translates and never
  names a resolution Tabularr shows.
- Reading a resolution word out of a file or release name (`TitleMetadataParser`,
  `ReleaseFactsParser`) and the player's streaming qualities (`HlsVideoMode`) are other questions
  and keep their own words.

---

## Connections in use — `ConnectionInUseSql` is the single authority

`App\Connections\Registry\ConnectionInUseSql` writes the two SQL conditions a read of a
connection's rows asks. A connection is in use when it is turned on and not deleted, so a
connection that is turned off keeps its rows and gives a title nothing until it is on again.
Tabularr can ask a connection when it is in use and holds an API key, which is a condition of its
own, because the rows a keyless connection stored stay true while a call to it fails. A read of
stored rows asks `predicate()` for a connection's ID, or `row()` for a joined `connections` row, and
only work that calls the service, such as a media manager's library binding or fill, asks
`canBeAskedRow()`.

- No SQL in `App\` spells either condition, `enabled = 1` beside `deleted_at IS NULL` or
  `api_key <> ''`, outside `ConnectionInUseSql`. The migration steps keep the SQL they shipped
  with. Enforced: `ConnectionInUseMustUseAuthorityRule`.
- A read that wants every connection that is not deleted, turned on or off, asks for
  `deleted_at IS NULL` alone, because that is another question.
- `Connection::isUsable()` is the PHP answer for one loaded connection, which also asks for an
  address.

## Work that needs a connection

A task, a schedule, a feature, a notification event, or a row of Setup that cannot work without a
media manager, a media server, or another connection declares a
`App\Connections\Registry\ConnectionNeed`, and `ProviderAvailability::meets()` is the one answer to
whether it is connected. A task declares its need as `requiredConnections`, which
`TaskConnectionPreflight::needOf()` turns into a `ConnectionNeed`, so Run Task and every schedule
of the task read the same answer. A feature declares `Feature::connectionNeed()`, and a
notification event `NotificationEventType::connectionNeed()`.

While the need is not met, the work is unavailable, not broken. The page that offers it shows
`ProviderAvailability::unmetSentence()`, such as "Needs a media manager or media server", once,
where the work lives, and offers no control that would do nothing or fail, such as a schedule's
Run Now. A connection that would meet the need but holds no API key is named in its place, as Run
Task names it, because the need's sentence would tell a person who has the connection that they
have none. A page that says it follows `connections-changed`, which every save of the connections
announces, so it changes in every open tab. The work does not run, and a
schedule of it is passed over with no log line, so it starts on its own once a connection is
added. With only metadata providers connected, Setup names them where it would speak of a
person's apps.

- No string in `App\` or in a view template says by hand what connection a piece of work needs,
  whether written whole, joined from pieces whose values PHPStan knows, or made by `sprintf()`.
  Enforced: `ConnectionNeedMustUseAuthorityRule`, which cannot read a piece known only at run
  time, such as `'Needs a ' . $role`. No script says it either, which
  `ConnectionNeedsAreReadFromOneAnswerTest` checks, because the rule reads only PHP. A website
  page may quote the sentence, because it describes what the app shows.
- `ConnectionNeedsAreReadFromOneAnswerTest` checks that each surface that offers such work reads
  `ProviderAvailability` for it.

---

## Requests to media servers stay on one title

A library scan and a metadata refresh are two different requests. A library scan reads the disk for
files that were added, moved, or removed, and is light. A metadata refresh asks the agents and
providers again, downloads images, and matches again, and is heavy. A request whose name says scan
can be a metadata refresh: Plex turns `force=1` into a metadata refresh of every item in the
section. So no code that talks to a media server builds a request with `force`, an analysis, or a
request for every Plex section, whoever starts it, and the one metadata refresh Tabularr sends is of
a single item by its own ID. Every sentence, comment, and test about these requests names which of
the two it means. docs/MEDIA_SERVERS.md "Library scans and metadata refreshes" lists every request.
The same holds for Sonarr, Radarr, Lidarr, Jellyfin, and Emby: no code sends them a refresh command
(`RefreshSeries`, `RefreshMovie`, `RefreshArtist`, or `RefreshAlbum`), a refresh that replaces an
item's metadata or images, a refresh of every Jellyfin or Emby library, or the start of one of their
scheduled tasks. Their rescan reads only the disk, and one with no title named goes only where a
person asked for a whole library by name, which `MediaManagerRequestsTouchOnlyChangedTitlesTest`
holds. Enforced: `MediaServerRequestMustStayOnOneTitleRule`.

## Title artwork addresses

`App\Web\Services\TitleArtworkUrls` gives the address of every image of a title a page shows:
a title's poster, banner, and fanart, a season's poster, and an episode's still. A page,
presenter, or dialog names the titles and the kinds it shows, and the authority reads every
source fact itself and answers each kind's address and the source it comes from, or none, which
the page draws as the empty frame. It answers a list of titles in a fixed number of queries, so a
page of 100 titles costs the same queries as a page of one. docs/METADATA_PROVIDERS.md
[Provider artwork and credits](METADATA_PROVIDERS.md#provider-artwork-and-credits) says which
source each image comes from.

- The rule of which source may hold an image is `App\Library\Artwork\TitleArtworkFacts::from()`,
  with `ArtworkFlags::mediaManagerMayHold()` and `ArtworkFlags::mediaServerMayHold()`, which the
  artwork route's walk asks too. Nothing else repeats it in PHP or in SQL.
- `ArtworkProxyUrlBuilder` writes the addresses, and only the authority and the artwork route use
  it. A caller never passes a source fact, never builds an address, and never adds to one.
- The artwork route answers a plain address that no media manager or media server gives an image
  for with the metadata provider's image, so an address the authority gave shows an image while
  any source holds one. Exporting artwork and a chat message's poster never read a provider's image.
- Enforced: `TitleArtworkAddressMustUseAuthorityRule`, which refuses a name of
  `ArtworkProxyUrlBuilder`, a string holding the route's path, and a concatenation whose written
  parts together write a title's artwork address in `src/` outside the authority, the builder, and
  the route, and `TitleArtworkAddressesComeFromTheAuthorityTest`, which refuses the path written
  as text anywhere else in `src/`, the views included, and in the browser scripts of
  `web/assets/js/app/`, where only the two scripts that match an address a page was given may
  name it.

---

## A title's year, date, and IDs — `ShownTitleIdentity` is the single authority

`App\MetadataProvider\Support\ShownTitleIdentity` gives the year and the release date a person
sees on a title and the IDs a search finds it by. The year is the title's own year, else the year
of its winning TheTVDB row, else of its winning TMDB row, as `MetadataProviderWinningRow` picks
each, because a match TMDB or TheTVDB found by searching the title's name fills none of the title's
own year, date, and IDs until a person confirms it. The date is the title's own date, else the date
of the provider whose year is the year the title shows, read in the same order, so the date and the
year never come from two providers. A search by a TMDB, TheTVDB, or IMDb ID finds a title by its
own ID or by its winning provider row's. Every place that shows, sorts, filters, groups, or counts a
title's year reads `titleYearSql()` or `yearSql()`: the media table's Year column with its filters,
sorts, and comparisons, the Posters view, the title page, the statistics, the New Subtitles page,
the tag editor, the watch history, and both searches. Every place that shows, sorts, or filters a
title's release date reads `titleDateSql()` or `dateSql()`: the media table's Release Date column
with its filters, sorts, comparisons, and styles, the Posters, Tree, and Folder views, and the title
page with the detail panel's title section.

- A rename, a `.plexmatch` file, an NFO file, a tag sync, a send to an app, the History rows that
  tasks and the library list export read, a match, and the API read the title's own year, date, and
  IDs, because an unconfirmed guess must never reach them. Enforced:
  `TitleYearMustUseShownAuthorityRule` and `TitleReleaseDateMustUseShownAuthorityRule`, whose
  `ALLOWED` lists name each class that reads the title's own year or date with the reason, and
  `TitleOwnYearReadersTest`, which pins the work paths.
- The authority is SQL that a statement reads the year, the date, or the ID through. The year the
  providers give is stored in a table of its own, which `App\Core\Database\ProviderYears`
  keeps with triggers, so the title's own columns stay what the merge wrote. See [METADATA_PROVIDERS.md](./METADATA_PROVIDERS.md#the-year-date-and-ids-a-person-sees).

---

## Displaying counts

Every displayed integer count uses `App\Core\Utils\CountFormatter` in PHP and
`app/count-formatter` in JavaScript. Both format US thousands separators regardless of the
browser's locale. `format()` and `formatCount()` format the number alone. `withNoun()` and
`countText()` append the caller's explicit singular or plural form, choosing singular only for 1.
The shared fixture is `tests/Fixtures/count-formats.json`.

A noun a count chooses goes through `noun()` or `withNoun()` in PHP and `countNoun()` or
`countText()` in JavaScript, whether the two forms are literals such as "file" and "files" or
forms the caller gives. A noun before a list, such as "The subtitle files" before their names,
is chosen by the list's count the same way. A verb or a pronoun that agrees with a count, such as
"is" or "them", is not a counted noun and stays where it is.

- No ternary in `src/` compares a value with 1 and chooses between a noun's two forms outside
  `CountFormatter`. Enforced: `CountNounMustUseFormatterRule`, and in JavaScript
  `tests/js/display-count-ownership.test.js`, which also refuses browser locale formatting.
- No string in `src/` writes a noun with its plural in parentheses, such as "file(s)",
  "match(es)", or "librar(ies)", because a person reads "Added 1 librar(ies)." on the Events page
  or in a task's log, while `withNoun()` writes "Added 1 library.". A text with no count writes the
  one form it needs. A regular expression's group, such as `Subtitle(s)?`, is not a plural, and a
  migration step that shipped keeps the text it shipped with, because `ReleasedSchemasTest` holds
  it to its hash. Enforced: `PluralInParenthesesMustUseFormatterRule`.
- Versions, IDs, ports, and measurements keep their own formats.

---

## Mercure (Real-Time Push)

All real-time push lives in `App\Realtime\Mercure` with one source of truth per concern.
Event catalog + JS handler contract: [`MERCURE_HTMX.md`](./MERCURE_HTMX.md).

1. Connection settings resolve once in `MercureSettingsFactory`, from the environment then
   config.json, into an immutable `MercureSettings`. There is no `app_settings` layer, so a DB
   restore cannot resurrect another deployment's hub. No other class reads `getenv('MERCURE_*')`
   or signs a JWT. `propagateToEnvironment()` exists only for a spawned subprocess. A browser
   subscribe URL comes from `MercureSettings::subscribeUrl()`. Enforced:
   `NoMercureEnvAccessRule`.
2. Topics come only from the static methods on `MercureTopics`, which is the catalog.
   Enforced: `NoMercureTopicLiteralRule`.
3. Payloads come only from the typed event factories in `App\Realtime\Mercure\Events`, with
   `MercureEvents` constants, and never from an inline `['event_type' => …]` array. Enforced:
   `NoMercureInlinePayloadRule`.
4. Publishing goes through `MercurePublisher`, and `MercureTransport`, which owns the JWT, the
   hub URL, curl, and the retry, is internal to it. `publishTaskEvent($jobId, $event)` handles
   the `/tasks` and `/tasks/{id}` pair. Enforced: `NoDirectMercureTransportAccessRule`.
5. A payload two topics share is one update naming both, never one update per topic. The hub
   delivers an update once to a subscriber however many of its topics match, so a page that
   holds both topics reads one publish per topic as one frame per topic. See
   `MERCURE_HTMX.md` § 4.

Publishing is best-effort. Every publish returns a `Result`, logged exactly once at the
boundary, and a hub outage degrades to no live update rather than a failed task. Diagnostics
go through `[MercureDiag]`. A server-side publish targets the hub over loopback, and a browser
subscribe URL is same-origin and relative, never `localhost` for a remote browser.

A new event takes a constant in `MercureEvents`, a typed factory in `Events/`, a topic in
`MercureTopics`, a JS handler using the shared contract, and an entry in `MERCURE_HTMX.md`.

---

## HTMX/API Error Responses Must Be Logged

Every error sent via `ApiResponder::error()` or `Response::json(['ok' => false, …])` must be
preceded, earlier in the method body, by a server-side log call describing the specific
failing condition and its inputs, in the same guard branch rather than a generic "start" line
that games the position check. A controller injects `LoggerInterface` to satisfy this.

Refused input logs at `notice`, never at `warning` or `error`. Each warning and error is a row
on Events, and whoever sent the input already reads the refusal in the answer.

- Refused input is a 4xx other than 401, 403, and 429. Those refuse access, and they keep the
  level they chose. So does a sign-in or token line that fail2ban reads, as
  [SECURITY.md](./SECURITY.md#addresses-in-logs) lists.
- A server-side failure, a 5xx or a broken invariant, logs at `error`.
- `Result::invalidArgumentFailure()` defaults to `notice`. Code with a caller nobody waits for,
  such as a schedule or a scan, states a higher level, so that refusal keeps its row. A
  controller that answers such a Result logs it with `->asAnswer()->log(...)`, which drops a
  refusal to `notice` and leaves every other failure as it is.
- A controller's own line after a logged Result is a `notice`, because the Result's level decides
  the row.

A reader sees a Result's message through `ReaderMessage::of($result)`. A database failure's
message is SQLite's own text and stays in the log, and the reader gets one shared sentence. A
full disk, a busy database, and a read-only one each have a sentence of their own, because the
reader can act on them. A database failure whose message is a sentence for the reader carries
`->withFailureReason(MessageAudience::Reader)`. A failure made from another one names its text
with `ReaderMessage::of()` and keeps it with `->withCause()`, so the log has the reason.

Enforced: `ErrorPayloadMustBeLoggedRule`, which is position-based, so treat a placeholder log
as a violation in review, `RefusedInputMustLogAtNoticeRule`, and `ReaderMessageMustBeUsedRule`.

---

## Expensive reads

A read that asks a media server or a metadata provider once for each account, or once for each
season, episode, or item, is an expensive operation, because its requests add up with the size of
the library and the number of people on the server. The Set Episode Order in Media Servers preview of one
series once read it once for each of the server's 64 accounts, one request after another, and
took 24.7 seconds, while every other page waited for a web worker. Such a read follows these
rules.

1. A read once for each account is never made on a page load, a partial a page draws by
   itself, or a preview, which is what a person reads before deciding. A preview says what can
   happen from what Tabularr already holds or reads in a few requests, such as the files whose
   marks would move if an account had watched them. A read once for each season, episode, or
   item serves a preview of the series a person opened only when it follows rule 3, as the Set
   Episode Order in Plex preview reads Plex's metadata service for a series' seasons four at a
   time, and never on a page load or a partial a page draws by itself.
2. It runs in a job, or in the action a person starts that needs it, such as Set Order, which
   reads the accounts' watch history when it saves it.
3. Its requests go a few at a time, never one after another and never all at once. The number
   in flight is a constant in `SettingsRegistry`, such as `PLEX_WATCH_ACCOUNTS_AT_ONCE`, within
   what the service allows, and `HttpClient::getEach()` takes it as its window.
4. Its steps are timed with `MonotonicClock` and written to the debug log, so a slow read on a
   person's server says where the time went.
5. A read that can take longer than a few seconds runs in a job that reports its progress over
   Mercure rather than holding a web worker, because a worker held by one person's wait is a
   worker every other page waits for.

`RequestsReadNoAccountOneByOneTest` refuses a class a web request reaches that takes a reader of
every account's watch history, such as `MediaServerWatchHistories` or `WatchHistorySaver`, or that
asks one for an account's marks, and names the few classes it allows with the reason each reads
no account's marks. It follows a class it reaches to every class that implements an interface
the class names and to the services a `ConnectionPortRegistry` it names holds, so a reader
behind a port is refused as one in plain sight is, and it names the few calls a class may make
on a reader with the reason each asks for no account's marks.

---

## Naming & Structure

- PHP source lives in `src/` under the `App\` namespace, so `App\Web\Foo` is
  `src/Web/Foo.php`. Tests live in `tests/` under `Tests\`.
- Folders are domain-first (`App\Library`, `App\Connections\Servarr`, …), so new code
  goes in its domain rather than a generic bucket. There is one class per file, and the filename is the
  class name.
- Suffix by role: `*Repository` for the DB, `*Service` for orchestration, `*Processor` for
  batch work, `*Task` for a thin entrypoint, and a plain name for a value object.
- Constructor-injected dependencies are `private readonly`.
- A typed instance property written only in `__construct()` is `readonly`, which is how the
  sentence above stays true. A write anywhere else, from a setter, a subclass, another class,
  or a test seam, leaves the property mutable. Enforced:
  `ConstructorOnlyPropertyMustBeReadonlyRule`.
- If a method needs section comments to be understood, it wants splitting.

### Folder boundaries

A new or reorganized folder names a domain concern shared by at least three classes.
Place a single class or a pair in the nearest concern folder. `Models`, `ValueObjects`,
`Support`, `Utils`, and `Services` describe class roles, so they do not add a layer beneath
a concern. Place those classes beside the other classes for that concern. A distinct
strategy family can have its own concern folder at the domain level.

### Layers

Every namespace under `App\` sits in one layer, and code names only its own layer and the
layers below it. The longest namespace that contains a class decides its layer, so
`App\Library\Watch` sits above the rest of `App\Library`. A row ending in `\*` is a
wildcard: each direct child of that namespace is its own unit, and an explicit row of the same
length wins. So `App\Connections\Registry` is Foundation, and every other child of
`App\Connections` is an adapter.

| Layer | Namespaces | What it holds |
|---|---|---|
| Composition | `App\Kernel` | The composition root and the DI providers. |
| Delivery | `App\Web` | Routing, controllers, presenters, views, and the HTTP API. |
| Application | `App\Tasks`, `App\Scheduling`, `App\Backup`, `App\Library\Watch` | What runs work: the task engine, the scheduler, backups, and the watcher that queues scans. |
| Adapter | `App\Connections\*` | One external API each. An adapter implements a role's ports and never names another adapter. |
| Domain | `App\Library`, `App\MediaInfo`, `App\MediaProcessing`, `App\MediaManager`, `App\MediaServer`, `App\MediaTable`, `App\Streaming`, `App\MetadataProvider`, `App\Nfo` | The library, its roles, and the media table's catalog. These name each other freely. |
| Platform | `App\Realtime`, `App\Notifications`, `App\Auth`, `App\Tools`, `App\Updates`, `App\ImageCache` | Services any domain uses: real-time push, notifications, credentials, managed tools, updates, and the image caches. |
| Foundation | `App\Core`, `App\Config`, `App\Connections\Registry` | The database, process, HTTP, and logging primitives, the configuration they read, and the connection type catalog. |

A lower layer that needs an answer from a higher one declares a port that the higher one
implements, and the kernel binds it. `WritePolicy`, `ConnectionTypeChangePurge`,
`JobCancelRequests`, `TaskFileHistoryPurge`, `NotificationPayloads`, and the `RemoteTagGateway`
family are the worked examples. A task reads its own options and hands a processing service plain values,
so `App\MediaProcessing` never learns that a run exists.

An adapter is reached the same way. Its module lists the services implementing its role's
ports, the DI providers build a registry per port from the installed modules, and domain code
asks the registry for the connection's type. [CONNECTIONS.md](./CONNECTIONS.md) has the ports
and the steps that add a connection type.

Two exceptions are data on the rule class, so each is visible and reviewed.

| Exception | What it allows | Current members |
|---|---|---|
| `VOCABULARY` | Any layer may name the type. The type imports nothing from `App\`, which the rule checks. | None |
| `ALLOWED_EDGES` | One class may name one class above it, with a one-sentence reason. | `WebKernel` builds the container. |

A new namespace fails the rule until it has a row in the table above and in `LAYERS`.
Enforced: `LayerDependencyMustPointDownRule`, with `LayerDependencyMustPointDownRuleTest`
checking that every `App\` directory has a layer and that every allowed edge is still used.

---

## Code style — PER Coding Style 3.0

PHP source follows [PER Coding Style 3.0](https://www.php-fig.org/per/coding-style/), the
successor to PSR-12. PHP CS Fixer applies it with the `@PER-CS3x0` rule set in
`.php-cs-fixer.dist.php`, and only the non-risky rules run, so a fix never changes behavior.
Both the source and template scopes sort imports alphabetically and remove unused imports.

- `composer cs` lists every violation as a diff, and `composer cs:fix` rewrites the files.
  Each runs the source tree first and the templates second, and stops at the first run
  that fails.
- PhpStorm formats the same way when PHP CS Fixer is its external formatter, under Settings,
  PHP, Quality Tools. Its own presets stop at PER Coding Style 2.0, which differs in operator
  line breaks, union type order, and the spaces in a multi-catch, so the fixer is the authority.
- View templates under `src/Web/Views/` follow a reduced set, because the fixer indents
  their PHP without seeing the HTML around it. A run that names templates together with
  other PHP stops. The docblock of `.php-cs-fixer.dist.php` has the mechanics.
- A template imports every class it names with a `use` line and refers to it by its short
  name. The template set's import rules rewrite an inline `\App\` name, so `composer cs`
  reports one.
- Fixtures under `tests/` are out of scope, because tests assert on their exact bytes and
  line numbers.
- A reformat is a commit of its own and never rides along with a code change, because it
  hides the change from review.

Enforced: `CodeStyleTest`.

---

## Spelling — American, identifiers, and prose

American English is used everywhere: `color`, `normalize`, `analyze`, `behavior`, `catalog`,
`center`, `gray`, `labeled`, `acknowledgment`. That covers identifiers and the words around
them, meaning a class, a method, a property, a CSS class, a test-method name, a docblock, a
comment, and markdown.

Enforced: `AmericanSpellingTest`. It splits every identifier on case and underscore
boundaries and checks the pieces, so a banned word counts only as a whole piece of a name,
and `recentResult` and `optimistic` are not hits.

Some words look British and stay, because something outside this repository chose them, and
respelling one breaks a column, a file format, or a saved row:

| Kept spelling | Owner |
|---|---|
| `colour_range`, `colour_primaries`, `colour_description_present` (+ `*_source`, the `MediaInfoVideo` properties, the display labels) | mediainfo emits these keys; the columns mirror them |
| `PrimaryColour`, `SecondaryColour`, `OutlineColour`, `BackColour` | SSA/ASS style fields, as written in subtitle files |
| `analyse`, `Analyser` | PHPStan's CLI verb, `PHPStan\Analyser\Scope`, `RuleTestCase::analyse()` |
| `labelledby` | the `aria-labelledby` HTML attribute |
| `dialogue` | not British here: American keeps the long form for spoken lines and reserves `dialog` for a UI box. Every use is subtitle dialogue, incl. the ASS `Dialogue:` keyword |
| the `web/assets/js/jassub*` scripts | vendored JASSUB, which `tools/build-jassub.mjs` writes |

Add to `AmericanSpellingTest::EXEMPT_TOKENS` only when an outside authority owns the
spelling, with the reason. Never add one to quiet a word this repository is free to rename.

A spelling sweep changes spelling alone. A reformat, a default, or a reworded sentence goes in
another commit, because a 600-file diff cannot be reviewed and an unrelated change hides
inside it. If an editor reformats on save, turn it off before the
sweep, and verify the result by rebuilding it from the parent with the substitutions applied
and diffing that rather than by reading it.

---

## Prose — comments, docblocks and docs

The first rule of every comment, docblock, and doc is to be understandable. Its reader, a
developer who has not seen the code yet, understands the text on first reading, and this rule
comes before every other rule in this section, so a count of words, sentences, or lines below
is a guide that gives way to it. A comment serves that reader while they have the code open
and want one thing: what the code does, or the constraint that the code does not show.

- Lead with the fact. The first sentence of a docblock says what the code does or
  guarantees, and any reason follows it.
- Write whole sentences, with their articles and prepositions. Never cut words to make a text
  shorter, because a longer text that is understood beats a shorter one that is not. A text is
  not made longer either unless that makes it clearer.
- A sentence joins a fact and its reason, or a rule and its exception, with "because", "so",
  "which", "when", or "but", so the reader sees how the two connect. One thought split into
  short sentences that the reader has to put back together is wrong, and each sentence of a
  paragraph follows from the one before it. A semicolon or a dash leaves the reader to guess
  how two clauses connect, so a joining word takes its place. A sentence that carries two
  separate thoughts is split between them, and never inside one.

  Wrong, from `docs/NFO_FILES.md`:

  > A file never changes identity. No title folds or splits because of one. A block joins the
  > episode of its video with its season and episode number. One whose numbers are not the
  > video's own joins none, and is marked.

  Right:

  > An NFO file never changes which title a video belongs to, so no title is merged with
  > another or split in two because of what a file says. A block in the file beside an
  > episode's video joins that episode when its season and episode numbers are the video's
  > own, but when they are not, it joins no episode and `numbers_fit` records the mismatch.

- No em dashes, parentheticals, arrows, bold, emoji, or capitalized NEVER and ALWAYS, because
  a constraint stated plainly is stronger than one shouted. Backticks around identifiers are
  fine.
- A list of three or more in a new or rewritten comment takes the serial comma, and spelling
  is American.
- Present tense, about the code as it is. History belongs in `CHANGELOG.md` and git, apart
  from a date that pins a measurement.
- A measurement is one line of quantity, unit, and condition, as in "0.76 s per 200-row chunk
  on a 136k-row library". It never gives the size of the maintainer's own library or server, or a
  count of what they hold, exact or rounded, and never names them, as "the live server" or "the
  reference library" does. It says "a large library", or "a library of more than" a round number
  where the measured time needs one to be true.
- One reason per constraint. A reason that needs a paragraph goes in a topic doc under
  `docs/`, and the comment names its heading.
- No narration of how the writer worked, and none of "silently", "quietly", "genuinely",
  "exactly", "the whole point", "load-bearing", "this is the fix for", "note that", or "it is
  worth noting".
- A docblock of about five lines is a guide, and a docblock takes the lines its reader needs
  to understand the code. One that states an invariant also says its failure mode. A comment
  that restates the code is deleted, and a file header longer than a screen becomes a topic
  doc.
- A mechanism is called by its identifier. One that needs a name needs a class or a doc
  heading.

A doc adds four rules: headings are nouns, a section opens with its conclusion, a list holds
parallel items, and a table replaces a paragraph that compares more than two things. A heading is an anchor and keeps its spelling, dash included. A
`CHANGELOG.md` bullet and a merge subject follow COMMIT_GUIDELINES, whose bold lead and dash
`ChangelogFormatTest` parses.

`ProseRulesPutUnderstandingFirstTest` checks that this section opens with its first rule and
that the rules it retired stay out of every tracked document, but no rule checks the prose
itself. A rewrite of existing comments is measured against this section, and it goes in a
commit apart from any code change.

---

## Prose — text the user reads

The first rule of every text a person reads is to be understandable. A person who has never
seen Tabularr understands the text on first reading. This covers the views, the messages, the
manual, the guides, and the websites, and it comes before every other rule in this section.

- Write whole sentences, with their articles and prepositions. "Episode ordering, under
  Advanced of a library or a show" is wrong. "Episode ordering, in the Advanced section of a
  library's or a show's settings" is right.
- When the reader has to find something, say what it is: the page, the section, the tab, the
  menu, or the button.
- Never cut words to make a text shorter. A longer text that is understood beats a shorter one
  that is not, and a text gets as many sentences as its reader needs. A text is not made longer
  either unless that makes it clearer.
- A count of sentences, words, or characters in this section or in STYLE_GUIDELINES is a guide
  that gives way to understanding. A limit the code stores, such as the length of a hover, moves
  a longer text to a place that holds it, such as a help icon, and never cuts its words.
- Names stay short because they are names. Options, buttons, field labels, and titles keep
  their limits, unless the name itself is misread.
- Never cutting words is for sentences and descriptions, and a column header over a short value,
  such as a count or a yes or no, is short, as `A:Tracks` and `S & E` are, because its tooltip holds
  the column's full name. `ShippedTemplatesSayWhatTheyShowTest` holds the shipped column templates
  to it.

A text never refers to the maintainer's own library or server, or gives a size or a count that comes
from them, exact or rounded. It says "a large library" instead, and an example shows made-up counts.

Say only what the person needs where the text stands. This chooses which facts a text holds,
and it never cuts words from the sentences that hold them.

- Never restate what the screen already shows, such as a count in a column or the order a menu
  names.
- A callout holds one fact. Two facts that both matter are two places, such as a callout and a
  tooltip, or a callout that shows only while its fact applies.
- A warning holds only the problem. What to do about it is an action, such as a button, or one
  short instruction.
- The reason and the mechanism go to a tooltip or a help topic, where the person who asks why
  finds them.
- Understandable still comes first, so a fact the person needs in order to act stays where it
  is, and this rule brings back no count of words or sentences.

A file, a folder, an episode, a series, or a movie is never called by a bare "name" or "its
name" in text a person reads. Say "file name", "folder name", "episode title", "series title",
or "movie title", so an episode's name is its episode title everywhere. A thing that has only
one name, such as a connection or a preset, may keep "name". A text that quotes another app's
own field, or a rename token, keeps that app's word.

Inline links to app pages use `AppLink::html()` with a `SettingsDestination` or `AppDestination` case.
Settings references show the navigation path and share their labels and markup.
Custom action labels use the same renderer, such as Add Trigger.
Navigation controls use an escaped `AppLink::url()` to keep their own layout.
Query parameters and section fragments pass through the helper so encoding stays consistent.
Enforced: `AppPageHrefMustUseAppLinkRule` flags literal page hrefs in Web markup.
Endpoint URLs and dynamic expressions are outside this syntax rule.

```php
<?= AppLink::html(SettingsDestination::Status, setting: 'status.health', section: 'health') ?>
<?= AppLink::html(AppDestination::Staged) ?>
```

A person looking at the application reads labels, descriptions, buttons, and messages rather
than the code. Write for that reader. `UiOptionLabelsAreNamesTest` keeps the option names
and the banned-word list true, and the rest of this section is the standard every rewrite
of existing UI copy is measured against.

Put the bottom line up front (BLUF). The first words of a description, a message, or a
tooltip say what happens, and the details that qualify it come after. "A search from the top
bar clears all filters" comes before the list of which filters those are. A reader who stops
after the first sentence still knows the outcome.

Capitalization follows what the text is. A name or a command takes title case, and text read
as a phrase takes sentence case. A name is something a person clicks, sets, or goes to, such
as a page, a dialog, a tab, a menu item, a button, a task, a setting, or an option. Other text
can name it, so its capitals mark it as a name wherever it appears. Everything else is read.

| Title case | Sentence case |
|---|---|
| Page, section, and dialog titles | Descriptions, hints, tooltips, aria-labels, toasts, and messages |
| Navigation, tabs, and menu items | Filter chips, badges, and status text |
| Buttons and links styled as buttons | Placeholders |
| Column headers | A label that is a sentence, such as a report's lead-in `This installation took` |
| Field labels, checkbox labels, and setting names | A heading or a dialog title that is a sentence or a question, such as `Discard changes?` |
| Dropdown, radio, and segmented-control options | |
| Task, feature, preset, and library names | |

Title case follows the Chicago Manual of Style, through `TitleCase::apply()`. Every word takes
a capital except the small words in `TitleCase::SMALL_WORDS`, which stay lowercase unless they
come first or last: `Copy to Clipboard`, `Load from File…`, `Show in Library`, and `Used By`.
A word that belongs to the verb takes a capital, as in `Set Up`, `Log In`, and `Turn On`. Each
part of a hyphenated word follows the same rules, as in `Write-Ahead Log` and `Burn-in`, and
the part after a prefix that cannot stand alone keeps its case, as in `Re-read` and
`Non-English`. A spelling
with its own capitals or a digit keeps it, as in `MediaInfo`, `API`, `x265`, and `1080p`, and so does
a name of a file that begins with a dot, as in `.plexmatch`.

A name keeps its capitals inside sentence-case text, as in "Run Scan & Update to fill the
gaps" and "Group Sources When Full combines each app's tags into one chip." A word is a name
when the UI shows it as the title of a page, a task, a panel, a command, a setting, or an
option. An ordinary noun stays lowercase in a sentence, so "Scans every library" keeps its
lowercase library.

Enforced: `UiCapitalizationTest` holds buttons, dialog titles, headings, column headers, menu
items, field labels, and options to title case, and filter chips to sentence case.

An option is a name. A dropdown, a radio group, or a segmented control lists names of at
most four words, with no parenthesis, no colon, no dash, no example, no sentence, and no
"recommended". What an option does is said once, in the field's description, and only when
the names do not already say it. `Relative  (3 hours ago)` is wrong. `Relative` is right,
with the description carrying "Relative shows 3 hours ago; Absolute shows
2026-05-31 14:22:00".

A field label is a noun phrase of two to four words in title case, such as
`Backup Folder` or `Retention Count`. It is not a question, not a sentence, and carries
no trailing colon.

A checkbox that turns on an action is labeled with that action as a verb phrase of at most
four words in title case, such as `Skip Files in Use` or `Ask Connections to Rescan`. A label that
says something else without a fifth word is listed with its reason in
`TaskOptionSchemaCheck::LONGER_LABELS`.
The same words name the option wherever it appears: a dialog, the Run Task panel,
Settings → Tasks, and the task monitor. A field that holds a value keeps a noun phrase.

A master switch, which other options depend on and fold away under while it is off, may
instead be named after the feature it turns on, such as `Subtitle Cleaning` or
`Advertisements`, because it turns a group of steps on and off rather than doing one action.
An option named after the feature it turns on, whose name a dialog's own switch shows too, is
listed in `TaskOptionSchemaCheck::FEATURE_LABELS`, as Exact Cuts is.

Enforced: `TaskOptionSchemaContractTest` holds every task and master checkbox to a verb
phrase, except a master switch, and holds a Settings toggle that seeds a master default to
that option's label.

A switch or checkbox that grants a permission is an exception to the label rules above.
Its label starts with Allow and names what it allows as a gerund, such as
`Allow Writing Watch History`, because a bare verb such as `Write Watch History` reads as an
action that writes. Its group heading names permissions, such as `Plex Permissions`, and not
changes. A refusal for want of one says which permission is off in which of Tabularr's
connections and where it is turned on, so it never reads as the service refusing.
`ConnectionChange::label()`, `heading()`, and `isOffIn()` hold these words for the
connections.

A field description usually takes one or two sentences. The first states the effect in the
present tense, leading with the thing that changes rather than with the control: "Backups older
than this are deleted", not "Controls how many backups are kept" and not "Choose how
many". The next says what the default does or what a blank means. A setting whose reader needs
more gets more sentences, and an explanation longer than a row holds goes in a help panel.

A value hint is about the value in the control rather than about the field. "Include `http://` or `https://`" and "A key is saved. Leave this blank to keep it"
are hints. STYLE_GUIDELINES "Where a field's text goes" defines what a hint and a
description each carry and where each one sits.

A section description is absent when the fields already say it. "Choose where backups are
written and how they are retained" is absent, because the fields say it. A section whose fields
leave the reader asking what it is for gets a description of the sentences the reader needs.

Leave placeholders empty when the visible label already explains the field. Use short,
neutral cues for search or compact controls, never invented sample values. Placeholders
do not replace labels. Format examples and instructions belong in persistent hints.
Hints showing the actual default used when blank, including resolved paths, are valid.
An empty select's placeholder is `Choose…`.

A button is a verb of one or two words in title case, such as `Save`, `Run Scan`, or
`Delete Library`. A destructive button names what it destroys.

A link that stands alone and leads to a website reads `Visit` and the site's host, such as
`Visit themoviedb.org`, in the app, the manual, and the guides. `Open` names opening a
connected app, such as `Open in Sonarr`, and a link inside a sentence is the name of what it
links to.

A confirmation says the consequence first and the buttons carry the verbs: "This deletes the
library's 12,431 entries. The files on disk stay." with `Delete` and `Cancel`. It never says
"Are you sure?".

A status, a toast, or an empty-state message states what is true and, when there is one, the
next action: "No tags have been indexed for this source yet. Run a sync first." One sentence
for each is a guide, and a message the reader would not understand in one gets another.

The typography rules are no em dash, no bold for emphasis, no exclamation mark, no emoji, and
no ALL CAPS for emphasis. The name of an option or a control, of the app or of a connected app,
is set with `option-name`, in a medium weight and the brighter text color, because it is a name
and not emphasis. A long text of
Tabularr, one of 40 words or more such as a long setting description, and each step of a step
list mark only the names a person must find or type, such as the control the sentence
asks the person to choose or the name it asks them to type, because a dozen marked names in one
text hide the one or two a person looks for. Every other name in such a text is plain, while a
short text marks every name, and so does a guide or a manual page, because a person reads it to
find each control it names. An arrow is
used only in a navigation path, such as `Settings → Libraries`. A number carries its unit with
a space, as `7 days` and `600 px`.
Enforced: `SettingsPathArrowsTest` holds the app's strings to that arrow, and
`SiteNavigationPathsTest` holds the site's text to it. Neither reads a code comment.

A text writes a name's mark through `App\Web\Presenters\OptionName::html()` in PHP, through
`optionNameHtml()` from `app/core` in a script, and as `*Name*` in a help page, with the name
spelled as the control shows it. The names come from the code rather than from a list kept by
hand, because `Tests\Support\Prose\UiNameList` reads them from where the code declares them:
the title of every setting row and of every field of a dialog or a builder, the options of
every select, segmented control, and radio group, every button, menu item, heading, tab, task,
page, section, and dialog, every Settings
path that `SettingsPath` builds, every path in another app that a text writes with
`SettingsPath::of()`, and every name that a text already marks, such as Sonarr's On File Import. Two
controls that show one name spell it with the same capitals, because a text that names the
control then matches each of them, and `UiNamesAreMarkedTest` fails on a name the list holds in
two spellings. A help page can also mark a control that the code does not hold as a whole
string, such as a menu item of Plex or a name the code builds from parts, because
`Site\Content\OtherControls` lists each one with where a person finds it. It
leaves out the names of Tabularr, of the connected apps, of the media tools, and of the
operating systems, which a text writes plain. A text that can show markup is a view's text
outside its PHP, a PHP or script literal that holds a tag or that a script shows as HTML, the
description of a Settings section, which the shell escapes except for the marks that
`OptionName::html()` wrote into it through `OptionName::keepMarks()`, and a help page. A tooltip, an `aria-label`, a placeholder, a native select's option, a toast shown as
plain text, a log line, the command line, and the API show no markup, so they name a control
without the mark, and so does a heading or a title, which is a name of its own.

A text that is stored or passed as plain text and that a page shows, such as a task's reason for
a file and its notes, a run's closing sentence, a tool's line on Settings → Media Tools, a health
issue, or an Events message, writes each name between asterisks, as `*Name*`, and carries it in an
`App\Core\Utils\NameMark` through `NameMark::fromStars()` or `NameMark::of()`. A task's declared
reason and the step of a `SkipNote` or a `MissingNeed` are read for asterisks when they are built,
before a value is filled in, so a file name that holds an asterisk stays as it is. The page draws
the marks through `OptionName::marked()` in a view and `markedHtml()` from `app/core` in a script.
`ViewEscape::escape()`, `escapeHtml()`, and the log files read the marks as plain words, so an
attribute, a tooltip, a toast, and a log line show the words alone. Every other reader of plain
text gets the words alone through `NameMark::plain()`, or `plainText()` in a script: the command
line, the sentences of the API, such as an event's message, a run's summary for a file, and a
problem's detail, a notification's message, a desktop notification, and the files the site and
the README are built from, while a path and a file name the API sends keep every character they
hold. A name in its mark takes no asterisks around it, because `NameMark::fromStars()` pairs only
asterisks around words and leaves the others as characters a person reads. `UiNamesAreMarkedTest`
reads every string literal under src/ outside the views that reads as a sentence, and every text
the code joins from pieces with `.`, whole, with the value of each constant, enum case, and
`SettingsPath` it brings, so a name a piece brings is held as one a literal writes, and the path of
a Settings page a sentence joins is held as a name wherever it stands. A joined text
of the kinds the plain exceptions allow is listed in
`tests/Unit/Web/Views/data/ui-name-joined-exceptions.php`, and
`tests/Unit/Web/Views/data/ui-names-not-yet-marked.php`, where the texts written before the rule
waited, is empty and may only stay so.
Enforced: `UiNamesAreMarkedTest` fails when any text that can show markup writes a name of the
list without its mark, except in a long text and in a step of an `<ol>` whose class names its
steps, such as `modal-steps`, where choosing the names is the author's. A view's text that an `if`
or an `else` splits counts the words of its longest piece, because a page never shows the
branches together, but the test reads pieces that a script shows one at a time, such as the
choices of a setting in a preset builder, as one text, so such a piece marks every name when it
is short on the page. A few uses are not held, because the test cannot tell a name there from a
plain word: a name of one word that opens a sentence, which is capitalized as every first word
is, a name inside a quotation, which copies another text, and a name that a capitalized word, a
number, an ampersand, or an arrow joins, which is part of a longer name, such as Media Server in
Plex Media Server or Groups in Users & Groups. Every other plain use of a name is an entry of
`tests/Unit/Web/Views/data/ui-name-exceptions.php`, which gives the words of the sentence that
allow the name, or the one help page about another app that names that app's controls plain,
and why. An entry that allows nothing fails the test.

A text names a Settings page through `App\Core\Utils\SettingsPath`, such as
`SettingsPath::Libraries->value` or `SettingsPath::Tools->then('Custom Executable Paths')`, and
another app's menu through `SettingsPath::of()`, because a browser may end a line at any plain
space and leave "Settings →" alone at the end of a line. The path joins "Settings", the arrow,
and the page's name with no-break spaces, lets a later step start a new line only before its
own arrow, and keeps the spaces of a step longer than 24 characters, so a long name still wraps.
A JavaScript module writes the same text with `settingsPath()`, `settingsLinkHtml()`, and
`navigationPath()` from `app/core`, the desktop shell with `text::settings_path()`, and the
website holds each path in a page's Markdown as it renders it. A view's link through
`AppLink::html()` is held already.
Enforced: `SettingsPathOnOneLineTest` refuses a "Settings →" written anywhere else in the app's
PHP, JavaScript, and Rust, and in the website's code and templates.

There is one name per thing across the whole UI: library, title, file, folder, task,
connection, scan, trash. Never write "media", "item", or "entry" for a file, never "directory"
for a folder, never "service" for a connection, and never "job" for a task in user-facing text.

A folder is a folder in every text a person reads, as Windows, macOS, and the library pages say
it: a setting's label such as `Trash Folder`, a description, a tooltip such as "Choose a folder",
an `aria-label`, a message, an Events row and its log line, the command line's output, the
manual, and the guides. A name that a program reads keeps the word, because changing it would
break a configuration, a script, or a saved link: a setting key such as `trash_dir`, a key of
config.json such as `global_config.db_dir`, an environment variable, an API field, a URL or an
anchor such as `#working-directory`, a class, a file, a log context key, and a value the command
line takes. A manual page that shows such a name keeps it in a code span and says folder in the
sentence around it. A search keyword keeps the word too, so a person who types directory still
finds the setting.
Enforced: `UserTextSaysFolderTest` fails on the word in the views, the PHP strings, the scripts,
the website, the installers' scripts, and the desktop shell, and lists each use that stays beside
its reason.

Text a person reads calls Tabularr by its name, never "the app", "this app", or "the
application". "Allow this app to write" is "Allow Tabularr to write", and "the app restarts" is
"Tabularr restarts". Where "the app" means another program, the text names that program, such
as Sonarr, or says which one, such as the calling app or the linked app. This covers the views,
the scripts, messages, task text, Events rows and their log lines, notifications, the
installers, the desktop shell, the manual, and the guides. Code comments and developer docs
are not covered.
Enforced: `UserTextNamesTabularrTest` fails on such a phrase in text a person reads, and lists
each phrase that stays beside its reason.

Spelling is American, and `AmericanSpellingTest` scans the views.

A list of three or more takes the serial comma before its last item, as in "Sonarr, Radarr,
and Lidarr" and "a path, a host, or a token". `SerialCommaTest` fails a list made only of app,
service, or format names that lacks it, in the website, the topic docs, the README files, the
API description, the preset templates, the brand guide, and the app's strings. A list built at
run time is joined by `ListWords::joined()` in PHP and `joinedList()` from `app/list-words` in
JavaScript.

A list of more than a few words is a bulleted list, or a numbered one when the order of its
items matters. A sentence of three or more long parts joined by commas and a last "and" or "or"
is a list the reader does not know they are reading, so a text that has one lists its parts
after a lead-in that ends in a colon. A short list of a few words each stays in its sentence.

A text states what Tabularr does and how it works, as a fact, and gives a result as an example
of it. It never reports what someone once tried, as in "on the test server" or "in a test",
because that reads as unsure of itself.

A text says a thing once. A paragraph never says the first sentence of its section again, and a
page's body never opens with the sentence its description shows above it.

A service is named by its short form alone, as in TMDB, and never spelled out beside it. TVDB is
written TVDB, and TheTVDB stays only in the credit that TVDB's terms ask for by that name, as
site/README.md "Prose on the site" sets out. Names in code, file names, and addresses keep their
spelling.

These words are banned in a UI sentence: simply, just, actually, genuinely, please, note
that, basically, easily, powerful, seamless.

A guide or manual page also follows site/README.md "Explain for a newcomer", which says what a
reader new to Linux gets explained, what goes in a fold and what is left out.

### The key a command is held with

A person on a Mac holds Cmd where a person on another computer holds Ctrl, so no text writes
either word itself. `App\Web\Config\CommandKey` decides the key from the computer the browser
runs on, whatever computer Tabularr runs on, and the layout writes it on the page's root element.

- A view writes `<?= ViewEscape::escape(CommandKey::current()->label()) ?>` where the key stands,
  as in "Ctrl+click a row", and a script writes `${commandKey()}` from `app/key-caps`.
- A chord, such as `Ctrl+A`, is written through `KeyCaps::html()` or `KeyboardChord::display()`, and
  through `chordText()` in a script. The saved chord keeps `Ctrl` on every computer.
- `aria-keyshortcuts` takes the key from `CommandKey::current()->aria()`, or from
  `ariaCommandKey()` in a script, because the attribute spells it Control or Meta.
- A text names only a key that works on that computer. macOS keeps some keys with Cmd, such as
  Cmd+Space for Spotlight, so `CommandKey::KEPT_BY_A_MAC` lists the ones that stay Ctrl there.
- A manual page writes Ctrl, and says once, at the first such key on the page, that it is Cmd on
  a Mac. A key pressed in a Linux terminal is Ctrl on every computer, so it gets no such sentence.

Enforced: `CommandKeyIsNamedInOnePlaceTest` finds either word in a text of `src/Web` or of a script.

### Names and paths a page shows

A name a person gave something, such as a library, a title, a folder, a file, a tag, or a
connection, can be written right to left or hold a direction mark such as U+202E. Written plainly
into a sentence it turns the rest of the sentence around, and written alone, as a library chip or
a group header, a number after it moves to its other side, so "סדרות 4K" reads "4 סדרותK". A view
writes every such name it shows through `ViewEscape::name()`, and a script through `nameHtml()`,
or `isolate()` of `app/core` for plain text such as a toast. A message a person reads, which is a
task's line that a task card shows as its Log line and Run Info shows when the run ends, a log
line that the Logs page shows, and the message of a `Result` that a run's error, a toast, and the
Events page show, writes a name through `LogText::name()` and a path through `LogText::path()`,
which put a first-strong isolate around a name that holds a right-to-left character or a
direction mark and leave every other name as it is. A path shown as the disk has it goes through `ViewEscape::shownPath()`
or `pathHtml()`, which isolates each name between its separators, so the path still reads left
to right and copies exactly as it is on disk. Each puts the value in a `<bdi>` element, and a
value that opens an isolate and never closes it, or closes one it never opened, gets the missing
marks from generated content that base.css draws from `data-bidi-close` and `data-bidi-open`,
which a browser shows and leaves out of what a person copies.

Enforced: `NamesAndPathsAreIsolatedTest` and `tests/js/names-and-paths-are-isolated.test.js`
find a shown name and a shown path that skip these helpers, and `NamesInMessagesAreIsolatedTest` a
name that an `emit()` line, a logger's line, or a `Result` joins without `LogText`, where an echo
that only looks like one, such as a season number, is allowed by an entry that says why. A plural
such as `$files` is read as a count, unless it is the list an `implode()` joins.
`LoggedPathMustUseLogTextRule` finds a path that a logger's line, a `BootError::log()` line, or a
`Result` message joins without `LogText::path()`, so a Windows path never shows with forward slashes. It knows a path by
a name such as `$path`, `$titleFolder`, `$directory`, `->path`, or `['path']`, or by `dirname()`
or a `PathNormalizer` method that answers a path, and a value whose type is a number is no path.
It cannot see a path under another name, such as `$target` or `$answers->unchecked`, or a message
built in a variable before the call, so a message that names a path that way writes it through
`LogText::path()` by hand. Text inside an option of a select holds no element, so a name there is written as it is.

### Names of the views of Metadata Matches

Each view of Metadata Matches is named by a short term for the state of what it lists, such as
No Match, Wrong Order, or Moved, which the legend under each area's heading and the
Metadata Matches page of the manual define once. `MatchesViewName` holds every name, its legend,
and `qualified()`, and the groups of Episode Matching keep theirs in `EpisodeOrderGroup::label()`.
The Matches list names a view by its term under its area. Every other place that names a view,
which is a button, a sentence, a tooltip, a notice, a page of the manual, or a page of the website,
writes the area's short name and a colon before it, such as "Title: Missing TVDB", "Episode: Wrong
Order", "Media Server: No Match", or "Compare: Only on TVDB", because a term such as No Match
names a view in three areas and reads as nothing alone. A name never uses "fits", and the words are
match, matches, and matched. A view's key, a group's value, and an address stay the same when a
name changes, so no link breaks. A view that another view takes in keeps no address, so its old
address reads as any unknown view does: No Match opens with a line that says the address names a
view Metadata Matches does not have.

In each area the views that wait for a person come first and the lists follow, every row at the
same spacing under the area's heading, whose rule is the only line in the area, so the lists read
as part of their area. `MatchesMenu` marks each view with `waits`, which a tone other than
`MatchesTone::Quiet` sets unless the view says otherwise, as a Missing view does, so a waiting
view added to an area lands among the first rows by itself. It marks No Match, the page to start
with in each of the three steps, with `start`, which the list and the tabs draw as the icon of the
Needs a Match band before its name.

Enforced: `MatchesViewNamesCarryTheirAreaTest` reads the strings of the views, presenters,
services, controllers, and scripts and fails on a view's name of two or more words written without
its area, outside the files that define the names and the few that name a state rather than a view,
each listed with why. `RetiredMatchesNamesTest` fails on a name a view or an area no longer has, such
as Moved Titles or Media Server Episodes, in a page or a template of the website, in the names and
tasks the release build exports, and in the strings of the app's code and scripts, because the site's
label check accepts any whole string the app still holds elsewhere. A retired name is added to its
list, with the name that replaced it, when a view or an area is renamed.

### A run's counts go under its results bar

A run's counts go under its results bar on the Tasks page, worded by
`TaskResultPresenter`, for every task, system or user, and the line under the task's name holds
only what is not a count: why the run ran, what it worked on, and an error's reason, in whole
sentences. A system task passes its count to its outcome as a `SystemTaskCount`, as
`new SystemTaskOutcome($line, count: new SystemTaskCount(1, 12, 'title', 'titles', 'changed'))`,
and the bar reads "1 of 12 titles changed" through the same `TaskResultWording::partOfWhole()` a
user task's results go through, so the two kinds of task keep one layout. The line never repeats
a number or a word of the bar, so a line that would say only what the bar says is empty, and it
names no "Completed", because the status column says it. A count that only makes sense inside a
sentence, such as the marks of each account a watch history save counts, may stay in the line.
A system task with nothing to count, such as a backup of one database, passes no count and is
named with its reason in `SystemTaskCountsUnderTheBarTest`, which fails on a task that does
neither, and on a counting task whose own tests do not call
`SystemTaskLines::assertLeavesTheCountToTheBar()` on the outcomes they build. That check passes a
task's own name, a button or a choice a line names in title case, and a number that counts another
thing, because none of them repeats the bar, and it names in its own list, with the reason, each
sentence kept on purpose although it shares a word with the bar.

### Alert labels

An alert label is the few words a row shows for something that asks for a look, such as a
label in the Alerts column of New Subtitles. It names the problem, with the noun the problem
is about first where the label has one, in sentence case, in at most three words and at most
20 characters, such as `Timing unclear`, `Too few lines`, `Ends early`, and `Ads found`.
An amount with its unit counts as one word, as in `Ends 4 min 4 s late`, and so do a count with
its noun, as in `Lines in 5 parts`, and the pair of frame rates in `Speed 23.976 to 25`. The whole sentence, with its counts, its reference,
and what to do, goes in the label's tooltip and nowhere else, so the label never grows to hold
it. A label is a name of the problem, which is why this limit holds where the rule against
cutting words holds for the sentence. A column of alert labels wraps its labels inside the
column, so a row with many alerts grows taller and never draws over the next column.

Enforced: `NewSubtitleAlertLabelRuleTest` holds every label the Alerts column of New Subtitles
can show to the limits, over the spans, the speeds, and the language names a label can carry.

### A confirm that destroys data

A confirm whose wrong text would cost the reader data lists what its action takes, and the list
and the writes that make it true are declared in one place. A change to the action then fails a
test until the declaration follows, and the line sits beside the write it describes.

- An enum in `App\Web\Confirm` implements `Consequence`. Each case is one line of the dialog,
  with `text()` and the `writes()` behind it: `table` for deleted rows, `table.column` for an
  overwritten column, and `config.<key>` for a key of config.json, which the test compares
  itself.
- The dialog prints `ConfirmLines::of()`. A page prints it in its `confirm-lines` script element
  for `app/confirm-lines`, an `hx-confirm` in `data-confirm-list`, and a confirm the server
  writes puts it in the options.
- A test in `tests/Integration/Web/Confirm` extends `ControllerDatabaseTest`, runs the action under `WriteRecorder::during()` and
  passes what it recorded to `AssertsConsequences::assertConfirmListsTheWrites()`. A write no
  line declares fails, and so does a declared write the action no longer makes. The test says
  why for each write it excuses.
- The seed reaches every step of the action, because a step an empty list skips records nothing.
- What the confirm says is kept is asserted in the same test, as rows and files still there
  after the run. `WriteRecorder` reads statements rather than rows, so it cannot see which rows
  a statement spares, and it does not record an insert.
- The test never pins the wording.

A confirm about sending, or about files on disk, is held the same way by asserting what the run
sent or what is left on disk.

`LibraryPurgeConfirmTest` is the pattern, and `HistoryConfirmsTest` holds three more dialogs to it. Enforced: `ConfirmLinesDeclarationTest` fails a
`confirmLines()` name no page declares, and an enum no test runs.

---

## Docs that follow the code — `covers` and `tools/docs-affected.php`

A change to behavior a page covers updates or reviews every page `tools/docs-affected.php`
lists for it. A guide or manual page under `site/content/`, a topic doc under `docs/`, and
`site/README.md`, `presets/README.md`, and `feedback/README.md` declare what they cover in a `covers` header, and the merge gate refuses a
merge that leaves a listed page unread.

- A `covers` entry is a path under the repository, a file or a folder, or an ID:
  `setting:<key>`, `task:<key>`, `page:<id>` or `route:<path>` of `api/openapi.json`. A page
  also covers every ID it references in its text.
- `php tools/docs-affected.php develop` lists the pages and topic docs a branch covers, each
  with the entries that matched.
- `tools/gate.php land` reads that list before it waits for its turn. A listed page the
  branch did not edit needs `--docs-reviewed=<page>`, which says it still reads true and
  which the merge message records as `Docs-reviewed: <page>`.
- A new or rewritten page follows site/README.md "Explain for a newcomer".
- A page names a setting, a task, or a page of the app by its ID, such as
  `{setting:library_read_only}`, and the site renders the app's current name.
  `php tools/export-site-names.php` rewrites `site/data/app-names.json` after a rename.
- A `*UI Name*` on a page is a whole string the app's code shows, so renaming a button
  fails the page that names it.

Enforced: `SitePagesTest` fails a guide or manual page with no `covers`, an entry that names
nothing, an unknown reference, and an unknown UI name. `DocsCoversTest` fails a topic doc or
`site/README.md` entry that names nothing. `SiteAppNamesTest` fails a stale names file.
`DocsAffectedTest` holds the list.

---

## Time measurement

In-process durations, timeouts, throttles, and budgets use an injected `MonotonicClock`.
Dependency-free bootstrap utilities and static utilities use `hrtime(true)`. Calendar
timestamps and values shared through a database, file, session, or another process use wall
time. A shared deadline stays in that clock domain.

`WallClockElapsedRule` rejects `microtime(true) - ...` and `time() - ...` in `src/`. Its
allowlist names each retained wall-clock expression and the persisted timestamp it compares.

---

## Testing

[`TESTING.md`](./TESTING.md) describes the suites, the shapes of a test that proves nothing,
and the visual suite.

Two frameworks, both mirroring the source tree:

- PHPUnit 13, where `tests/Unit/` and `tests/Integration/` mirror `App\`, run through
  `composer test`. Build a double with `self::createStub()` unless the test sets an
  expectation on it, in which case use `$this->createMock()`. `with()` only chains off
  `expects(...)` and never off a bare `method()`, and the suite reports zero "no expectations
  were configured" notices, so a new one is a signal rather than noise. Test the Result
  outcome, meaning success or failure and the subtype, rather than the internal calls. A
  setup call made for its side effect is wrapped in `AssertsResults::assertSucceeded()`
  rather than having its Result suppressed. A repository test uses in-memory or temp SQLite
  and never the live DB.
- Vitest on jsdom, where `tests/js/` mirrors `web/assets/js/app/`, run through `npm test`.
  There is one test file per module, and the global setup in `tests/js/setup.js` mocks
  `window.mediaUiBootstrap` and `appState`.
- Contract fixtures for the external integrations. Sonarr, Radarr, Lidarr, Plex, Jellyfin, and
  Emby answer shapes this project does not control, and a hand-written payload says only what
  its author believed. Recorded responses live in `tests/Fixtures/Contracts/` and are replayed
  through the real clients and mappers by `tests/Integration/Contracts/`. Re-record after
  upgrading a product, so shape drift arrives as a fixture diff rather than a null column, and
  never hand-edit a recording.
  The workflow, the redaction, and anonymization rules, and what each field of the envelope
  means: [`tests/Fixtures/Contracts/README.md`](../tests/Fixtures/Contracts/README.md).

A PHPUnit test that reads a folder of the repository whole, such as every view under
`src/Web/Views`, declares that folder with `#[ReadsFolders('src/Web/Views')]` from
`tests/Support/ReadsFolders.php`, because `php tools/gate.php check` runs it for a changed file in
that folder only when it declares the folder. A temporary folder, one view the test renders, or a path
in a message is no folder the test reads, so it declares none of them. A test that reads the
constants of some names from every class of a folder declares the folder and the names with
`#[ReadsConstants('src', 'FILE_NAME')]` from `tests/Support/ReadsConstants.php`, and the check runs it
for a changed class that declares one.
[MERGE_GATES.md](MERGE_GATES.md) "A session's check" says how the check reads both attributes.

### Never let the development machine decide what a test covers

When an outcome depends on something the machine supplies, such as a reachable service, a
binary's version, an env flag, or a captured stream, a test written against the local answer
freezes that machine's answer. The branch that machine cannot enter never runs, and its
assertions go meaningless while staying green. A characterization golden is the most
exposed. Inject the environment-dependent collaborator, mock it, and pin both answers. Two
questions catch it:

1. What does this assertion depend on that I did not write?
2. Which branch can this machine never enter? (That one most needs the test.)

Then prove the gap by mutation: break the production line the test claims to cover, and if it
stays green it never covered it. Where a real environment disagrees with the machine that
wrote the test, diff against that environment.

### A gate proves it inspected something

A test that collects a population, filters it for offenders, and asserts the list is empty
passes when the population is empty. In this repository that is how a gate stops working:
a glob with no `**` support, a directory that moved, or a constant the bug itself empties.
Such a gate asserts a floor on what it collected and asserts that its detector still fires
on a planted offender, which are two different failures. It enumerates the live source
rather than a hand-kept mirror, because a mirror fails only when someone remembers to
update it. A rise in the PHPUnit warning or skip count is read as a gate losing its input.

### Mutation testing

A test that has never been watched to fail is evidence of nothing. `composer mutate` runs
Infection over a change, and a test is proved by capturing a run before it and after it and
comparing them by named mutant. [`MUTATION_TESTING.md`](./MUTATION_TESTING.md) is the guide,
and [`TESTING.md`](./TESTING.md) "Mutation testing traps" lists every way a run can report
a result the code did not earn.

---

## External triggers use the HTTP API — never a cross-user CLI shell-out

The SQLite databases have exactly one writing OS user, the FrankenPHP web user. An external
app, such as a Servarr Connect script or cron, triggers a task through the authenticated HTTP
API at `/api/v1/*` or a hook at `/hooks/*` so the work runs in-process as that user, because a shell-out to
`bin/run.php` as another user produces an unfixable `SQLITE_READONLY` on the WAL sidecars.
Background: `docs/API.md`.

- Token auth: every `/api/v1/*` endpoint calls `V1Auth::authorize($request, $scope)` first,
  which hands a Bearer token to `ApiAuthGuard::authenticate()`, and every `/hooks/*` URL calls
  `ApiAuthGuard::authenticate()` itself. Tokens are scoped
  (listed in `ApiTokenService::SCOPES`), revocable, and managed in Settings, on the Sonarr and
  Plex API-key model, where the plaintext token is itself the indexed lookup key, which
  `docs/SECURITY.md` covers. A missing or invalid token answers 401 and a wrong scope answers
  403. A request carrying its own token is the only POST that skips CSRF.
- One lifecycle owner: launch, cancel, and retry live in `TaskLifecycleService`, and
  `TasksController`, the v1 `JobsController`, and `TriggerHookController` delegate to it. Never
  re-implement cancel or retry in a controller.
- Responses via `V1Responder`, whose refusals are RFC 9457 problems with an `ErrorCode`.

### One source of truth for Servarr connections — never `getenv('RADARR_*'/'SONARR_*'/'SERVARR_*')`

Connection settings normalize once, through `ConfigNormalizer` into typed `Connection`
models, and are read through `ConnectionRegistry`, which is VersionedCache-backed, so a save
refreshes every worker. Resolve by ID via `ConnectionRepository::resolveById()`. Enforced:
`NoServarrEnvAccessRule`, whose allowlist is empty, so nothing may read these.

`App\Connections\Registry\ConnectionRole` says which connection types are media managers, media
servers, or processing. Code that needs such a list reads `ConnectionRole::MediaManager->types()`
or `ConnectionRole::forType()` rather than spelling out `['radarr', 'sonarr', 'lidarr']`.
`ConnectionRoleTest` holds every `service` CHECK in the schema to one role's types.

Outside its adapter, code does not name a connection type. A string literal whose whole value
is a type, such as `'plex'`, and a call of `ServarrTypeMeta::forType()` each decide something
per type, so a new type would edit that file. Read the type's descriptor from
`ConnectionTypes`, or call the port its module registers, as [CONNECTIONS.md](./CONNECTIONS.md)
describes. Enforced: `ConnectionTypeMustNotBeSwitchedOnRule`. It reads the types from the
modules and exempts the adapters and the migration steps. Its allowlist names each file that
still does it, with its row in
[CONNECTIONS.md "What a new type does not get"](CONNECTIONS.md#what-a-new-type-does-not-get).

Outside `App\Connections` and `App\Kernel`, code does not name a class of an adapter folder,
such as `App\Connections\Servarr\Updates\ServarrProcessor`. A caller that imports, extends, or
constructs one would need rewriting for a type its adapter does not speak, so it calls the
port the module registers, through the port's registry. `App\Connections\Registry` is no
adapter, and a `{@see}` in a docblock is no name. Enforced: `ConnectionAdapterMustNotBeNamedRule`.
Its allowlist names each file that still names one, with its row in
[CONNECTIONS.md "What a new type does not get"](CONNECTIONS.md#what-a-new-type-does-not-get).

---

## The public API — `/api/v1` is a contract

`/api/v1` is the app's public API, described by `api/openapi.yaml` and by [API.md](API.md).
Read its [Conventions](API.md#conventions) before adding an endpoint.

- A v1 controller lives in `App\Web\Api\V1\Controllers` and answers only through
  `V1Responder`, so every response has the `data`, `page`, or problem details shape and
  `X-Request-Id`. Enforced: `V1ControllerMustUseV1ResponderRule`.
- Every log line a web request writes names its ID as `[req=…]`, because the kernel opens
  `RequestLogContext` for the request and closes it in a `finally`. Nothing else opens it,
  and nothing reads the ID from it except the logger.
- Every v1 endpoint calls `V1Auth::authorize()` with its scope first. A Bearer token is
  checked by `ApiAuthGuard`. Any other request is the browser session, which the kernel has
  already passed through `AuthGuard` and the CSRF check. The scope is the operation's
  `x-required-scope`. Enforced: `V1HandlersAuthorizeFirstTest`, which dispatches every v1
  route against controllers holding nothing but a refusing `V1Auth`.
- The description is written first. An endpoint lands with its operation in
  `api/openapi.yaml`, the `api/openapi.json` that `php tools/openapi-build.php` writes from
  it, and a test that validates a real response through `OpenApiResponseValidator`.
  Enforced: `OpenApiRouteInventoryTest` and `OpenApiDocumentTest`.
- JSON field names and query parameters are camelCase. Enum values and error codes are
  lowercase snake_case. Timestamps are RFC 3339 in UTC.
- A collection pages by cursor through `PageRequest` and `Page`, sorts through `SortSpec`, and
  embeds related resources through `IncludeSpec`. No collection offers an offset.
- An error is a `Problem` carrying an `ErrorCode`. A new code is a new case and a new value
  in the description's `ErrorCode` schema.

---

## Commands are argv lists — never `escapeshellarg()`

Build every external command as an `App\Core\Process\CommandLine` and let
`CommandRunner` hand its `argv()` to `proc_open()`. Do not concatenate a command string,
and do not reach for `escapeshellarg()`, because `ShellArgumentMustUseCommandLineRule` fails
the build on it. A class that starts a media tool itself takes `spawnArgv()`, which names the formats
ffmpeg and ffprobe may read a file as.

On Windows `escapeshellarg()` does not quote `%`, `!` and `"`, and replaces each with a
space, because the string is bound for `cmd.exe` where no quoting suppresses `%` expansion.
PHP on Windows gives:

```
escapeshellarg('C:\media\Airplane!.srt')  →  "C:\media\Airplane .srt"
escapeshellarg('Movie 100%.mkv')          →  "Movie 100 .mkv"
```

Both characters are legal in filenames and common in media titles, so such a command
addresses a path that does not exist, and the run reports success with the file skipped.
`proc_open()`'s array form bypasses `cmd.exe` entirely, so there is nothing to defend
against.

- One argv element per token. `-i` and the path are two elements, and `--file=<path>` and
  `title=<value>` are one each. An option and its value are never one string.
- Shell syntax stops being syntax. `2>&1`, `2>NUL`, `|`, and `&&` would reach the program as
  literal arguments. Nothing needs them, because `CommandRunner` already merges stderr into
  `output()`, so remove them rather than translating them.
- Start a media tool's command with `ToolPathResolver::commandLine()`. It knows its tool by the setting
  it came from, so a wrapper script of any name is treated as the tool, and
  `WrapperScriptToolTest` fails on a command started from `path()`. A caller that rebuilds a command
  starts from `withoutArguments()`. `command()` returns an
  `escapeshellarg()`-wrapped token for the one remaining shell-string builder, and as an argv
  element its quotes would become part of the filename. All of them go through the resolver and never
  through `tools.*_path` directly, because a blank key means "find it for me" and the answer
  is frequently a path the OS cannot resolve from the bare name, such as the app's own
  `<data root>/tools/` install. A setting read directly reports a tool as found that will
  not spawn, and skips `ToolPathTrust`. When nothing will run, the resolver returns the bare tool
  name rather than the setting.
- `render()` is for logs, and for the two launchers that need a string: the POSIX
  `nohup … & echo $!` background spawn, and Windows `bypass_shell`. It quotes per platform.
  Never hand its Windows form to `exec()`, `shell_exec()` or `popen()`, which go through
  `cmd.exe`, and use `argv()` there.

The allowlist in `phpstan.neon` names the few classes that must build a string, each with
its reason on the class. None of them puts a media path on a Windows command line.

`Tests\Integration\Core\Process\CommandLineArgumentFidelityTest` proves a real child
receives `Airplane!.srt` and `Movie 100%.mkv` byte for byte, and pins the hazard itself so
a green run means argv avoided a problem that is demonstrably present.

---

## The process environment

The environment carries a child's identity and nothing about a run. Every spawned process
inherits it, and a task worker keeps it from one job to the next, so a value set for one run
reaches the next run's children unless something clears it. A run's options, targets, and
gates travel through its job row and `TaskRunOptions`.

- `putenv()` in `App\` belongs to the classes that own the environment, each named on the
  rule's allowlist with its reason. `TaskWorkerService` publishes the variables
  `RunEnvironment` names for its subprocesses, the running job's ID and where its lines are
  logged, and clears them in a `finally`.
- A child's environment is built through `ProcessEnvironment::forChild()` rather than handed
  over from `getenv()`. A variable named with digits alone breaks the `getenv()` shape, and
  Windows copies the block into a fixed buffer, and the method fails on either rather than
  spawning.
- A test that sets a variable restores it in `tearDown()`, because the next test in the same
  process reads it.

Enforced: `ProcessEnvironmentWriteMustBeOwnedRule`.

---

## The host platform

`App\Core\Platform\HostPlatform` is the one place that reads which operating system this
process runs on. Its cases are `Windows`, `Linux`, `MacOs`, and `Other`, and
`HostPlatform::current()` maps `PHP_OS_FAMILY` onto them, so a platform such as macOS is
decided once rather than at every branch.

- Every branch in `src/` and `bin/` asks the enum. `PHP_OS_FAMILY`, `PHP_OS`, and a
  `DIRECTORY_SEPARATOR` compared with a string are other ways to ask the same question, and
  none of them is used. `DIRECTORY_SEPARATOR` that joins or splits a path stays.
- `isWindows()` and `isPosix()` cover the two-way branches. A branch that means Linux alone
  compares with `HostPlatform::Linux`, so a Mac takes the side it takes today until macOS
  work gives it its own.
- A class whose platform branch a test must reach takes a `?HostPlatform` constructor
  argument that defaults to `HostPlatform::current()`. A test passes a case, or
  `HostPlatform::fromFamily()` for a family the enum folds into `Other`, as
  [Never let the development machine decide what a test covers](#never-let-the-development-machine-decide-what-a-test-covers)
  asks.

Enforced: `HostPlatformMustBeAskedRule`.

---

## Media kinds

`App\Config\Model\MediaKind` names the three kinds of media: `Movie`, `Series`, and `Music`.
Each layer's spelling of a kind is a case's value or the answer of one of its methods, such as
the path type, `titleKind()` and `entrySearchType()`.

Code outside the enum does not decide by a spelling. A spelling compared with `===` or `!==`,
used as a `match` arm, listed in an `in_array()` haystack or compared with a kind column in
SQL becomes a comparison with a `MediaKind` case or a question to the enum, so a rule that
differs by kind lives in one place. The adapters keep their remotes' own words, and the
migration steps and the current schema spell the stored values.

A decision every kind must answer is a `match` on `MediaKind` with no `default` arm, so a new
case fails PHPStan until each one is answered. [MEDIA_KINDS.md](./MEDIA_KINDS.md) is the
contract: what the enum owns, where a per-kind rule lives, and the steps that add a kind.

Enforced: `MediaKindMustNotBeSpelledRule`. It reads the spellings from the enum and allows no
file. Its `NOT_A_KIND` names each method where a spelling is another word.

---

## SQLite connections go through `SqliteConnectionFactory`

Opening a connection (busy timeout + WAL/synchronous/cache_size PRAGMAs + writability probe) is
centralized in `SqliteConnectionFactory::open()` and `configure()`. Never hand-roll a
`new SqliteConnection(...)` with PRAGMAs in a DB class, because two connections with different
busy timeouts give up on a lock at different times. Verify writability with `probeWritable()`, which checks the file, its directory, and the `-wal`
and `-shm` sidecars, because a `CREATE TEMP TABLE` write cannot detect a read-only main DB.
`SQLITE_READONLY`
maps to `Result::databaseReadOnlyFailure()` (warning level, actionable message) so best-effort
writes degrade cleanly.

---

## Caching & cross-worker invalidation (`App\Core\Cache`)

FrankenPHP worker mode = multiple long-lived processes, each with its own container; instance
caches survive across requests, so a config write in worker A is invisible to B/C/D.

- All config caches go through `VersionedCache`. The version counters live in the
  `cache_versions` table, in the main DB, with one row per namespace in `CacheNamespace`, and
  the payloads live only in per-worker memory and are never persisted, so do not "optimize"
  them into the DB. A consumer calls `get(namespace, key, loader)`, and a writer calls
  `bump(namespace)` after every successful config write, best-effort, so it logs and never
  fails the write. `beginRequest()` refreshes the version memo at the top of every web request
  and CLI iteration.
- Both of `Config`'s overlays are versioned: `APP_SETTINGS`, bumped by
  `AppSettingsRepository::upsert*`, and `CONFIG_GLOBAL`, bumped by `ConfigJsonStore::mutate()`,
  the single config.json write choke point. `ConfigSettingsHydrator::hydrate()` refreshes both
  on every request, and a failed document load skips the refresh rather than resetting a live
  worker to defaults. The boot-only values are not refreshed and need a restart by design:
  `data_dir`, `log_dir`, `db_dir`, `main_log_filename`, and the data root itself, which is
  `App\Config\AppDataRoot`, the single authority for where user data lives (see
  docs/DATA_DIRECTORY.md). Template globals rebuild in
  `WebRuntimeBootstrapper::beginRequest()`, and a per-save re-sync is never re-added, because
  it only ever fixes the saving worker.
- Version storage is `CacheVersionRepository`: one atomic
  `INSERT … ON CONFLICT DO UPDATE SET version = version + 1 … RETURNING version`, run through
  `SqliteStatementRunner::executeReturning()`, which returns the value that write produced.
- Never bump from a per-row write funnel, and invalidate where the data changes wholesale. A
  bump is an upsert on the shared library DB, so one per scanned file is a write storm that
  contends for the writer lock the scan needs, and `field_population` reached 2.1M on a
  large library that way. A coalescing `bumpDeferred()` does not help, because
  `beginRequest()` flushes unconditionally and every worker-loop iteration calls it, so during
  background work it collapses back to about one write per iteration. Bump at a coarse
  boundary instead, such as a completed unscoped library scan that changed something or a
  settings save, and give the namespace a TTL through `CacheNamespace::ttlSeconds()` as the
  backstop. Reach for a TTL only when staleness is cheap, meaning a decorative hint rather than
  anything a user would notice being wrong, and when a namespace carries one, pass
  `$shouldStore` to `get()` so a transient failure is not pinned for the whole window.
- Cache-table DDL lives in `CacheSchema` (idempotent, and with no `SCHEMA_VERSION` bump, the sanctioned
  exception, cache tables are discardable). Tables are named `cache_*`, live in the main DB
  so backup/restore stays coherent.
- A materialized computation is not a `VersionedCache` candidate. A task-warmed,
  restart-surviving result such as `runtime.cache_library_statistics` is DB-persisted by design, with every
  staleness rule in one dedicated `*Cache` class. TTL and freshness are a per-call argument
  rather than a setter on a long-lived object.
- A cache keyed by what you walk is bounded. Use `LruMemoryCache` with a capacity sized to the
  working set, declared in `SettingsRegistry`, rather than to the walk, because an unbounded
  per-item map on a library-sized walk is a copy of the remote API growing until the process
  dies. Hold only the projection you read rather than the raw API records. Stream a
  library-sized response body with `HttpClient::getToStream()` and `JsonArrayStream`, so
  resident bytes track the largest element rather than the response. A chunked scanner rescans
  from the offset after a refill, tested at read sizes 1 to N. The numbers are in
  [PROCESS_LIFECYCLE.md "Memory in a long-lived process"](PROCESS_LIFECYCLE.md#memory-in-a-long-lived-process).
- A backup restore needs no restart. `SqliteFileSwap` swaps the file, the `DatabaseEpoch`
  token tells every process to reopen, and `VersionedCache` drops what it cached from the old
  file. On Windows the swap waits for the next start. DATABASE_RESTORE.md has the steps.

- Never memoize request-scoped or run-scoped state on a container-lifetime object. The
  container is built once per process, a worker then serves thousands of requests and a task
  worker drains many jobs, so the first one through pins its answer for every later one. It
  says nothing, happens only under load, and differs per worker, which is why it reproduces on
  a production server and not under `php -S`, which boots per request. Write the `Request`
  nowhere, and read a superglobal into a local. The per-run options are the subtle half and cut
  the other way: holding `RunOptions` or `TaskRunOptions` is required, because they are DI
  singletons meant to be asked live, while `$this->dryRun = $options->isDryRun()` is the bug.

- A class that memoizes itself into a `static …Memo` is a constant-folded catalog, and it
  reads no request, config, clock, or filesystem, because the memo answers every later caller
  with the first one's world.

Enforced: `ConfigWriteMustBumpCacheRule`, which recognizes a write by its marker, so a new
persistence mechanism in a writer class needs its marker added to the rule.
`NoInstanceConfigCacheRule`, which refuses an instance-level `$cached*` or `$*Cache`
property in a service or repository. `NoRequestStateOnLongLivedServiceRule`, which refuses
the object for a per-request type and only the frozen value for a per-run singleton.
`ConstantFoldedCatalogMustStayPureRule` for the static memos.

---

## Settings storage — one owner per key

Every setting key has exactly one writable store. [SETTINGS.md](SETTINGS.md) describes the
registry and the two stores.

- config.json owns the deployment-shaped keys, such as directories, Mercure, and
  `minimum_log_level`, and writes go through `ConfigJsonStore::mutate()`. A boot-only key
  requires a worker restart by design.
- `app_settings` owns user preferences (`general.*`, `ui.*`, `tasks.*`, `backups.*`,
  `media_table.last_*`, …) and operational state, and writes go through
  `AppSettingsRepository`.
- `SettingsRegistry` is the go-to file for app defaults, and declares the key, the type, the
  default, the bounds, and the owning store. Its scope is every user-configurable default
  rather than the user-exposed settings alone, so a curated value with no UI lives as a plain
  typed `public const` member. A new tunable-shaped constant, meaning a timeout, a TTL, a page
  size, a threshold, a batch size, or a curated map, is declared here rather than buried in a
  service, and `TunableConstOwnershipTest` fails the build otherwise, with its allowlist
  recording the deliberate exceptions. Three things stay out: a tier-3 task option default,
  which the precedence chain owns, an `App\MediaProcessing` value-object default, which
  layering owns, and a true invariant.
- Never dual-write a key, dual-read one, or add a DB overlay for a config.json key. The
  registry owns every default. Read an `app_settings` key via `Config::settingString()`,
  `Int()` or `Bool()`, with no default parameter, or through a repo read falling back to
  `SettingsRegistry::default*($key)`. Never restate a default inline, which
  `SettingReadMustUseRegistryDefaultRule` enforces. Its exemptions are `Config`'s own
  wrappers and `LogClock`'s `''` timezone sentinel. `default*()` throws on an unregistered
  key.
- Web scalar preferences read the hydrated overlay through `WebSettingsReader`, which
  preserves their string, boolean, and integer normalization. Registered defaults still
  come from the registry. `SettingReadMustUseRegistryDefaultRule` rejects registered
  scalar `getByKey()` reads under `App\Web`. Its named allowlist covers
  `MediaDetailController`, `LibraryStatsController`, the worker bootstrap's persisted
  version comparison, and `StarterPresetSeeder`. JSON reads stay repository-backed.
- Read a config.json key, one whose registry row says `store=file`, via
  `Config::fileSettingString()`, `Int()` or `Bool()`. `setting*()` on such a key returns the
  registry default whatever the file says, so a read through the wrong store looks right
  until someone changes the value. `SettingReadMustMatchItsStoreRule` enforces the match.
- To add a setting, write the registry row, then the reader, then the UI field on its settings
  page and the page's `$keys` list, and then see `SettingsKeyOwnershipTest` go green. It fails
  in both directions: a key read nowhere, or a key read with no row.
- Ownership is two-armed. A key is file-backed when the registry says so, or when the live
  document already carries the key. The second arm covers global keys with no registry row,
  such as `log_dir`, `db_dir`, and the `mercure_*` set, which a settings import rejects
  through `SettingsStoreReader::fileBackedKeyLookup()`. The single-key `/settings/save`
  route accepts only a registered `app_settings` key that is not `internal`.
- A key that decides what code the install runs or trusts goes in
  `SettingsRegistry::HAND_EDITED_KEYS`. `ConfigJsonStore::mutate()` keeps each as the file has it,
  so only a person editing config.json changes one.
- Form reads go through `SettingsStoreReader` and read the raw configured value, never a
  `Config` getter with fallbacks, because a resolved value makes "use the default" look
  explicitly configured and saves it back as such.
- Never seed a config-owned key into `app_settings`, on a page load or an import, because an
  import skips file-backed keys. A DB restore restores preferences, and the infrastructure
  stays with the deployment's config.json. That split is intentional.

- `advanced => true` is a visibility hint rather than a behavior change. It marks a key the
  settings pages hide until the "Show Advanced" switch is on. The row still renders, a change
  to it still posts, and Reset still covers it, and the hiding is one CSS rule keyed on
  `data-hide-advanced`. Never remove an advanced row from the DOM, because the dirty tracker
  and Reset read the form, and a key missing from it can be neither saved nor reset. The flag
  is the single curation point, and a view marks the row with the `$adv('the.key')` helper
  from `partials/settings/_advanced.php`, spelling the key as a literal. A section whose every
  row is advanced carries the marker on its `<section>`, because hidden rows do not hide
  their section. Details and the reasoning:
  [SETTINGS_UI.md, "Show Advanced"](./SETTINGS_UI.md#show-advanced).
- A settings page save sends only the settings changed on that page since it loaded or last
  saved, plus every setting a Reset loaded. The page form carries
  `data-settings-form-post="changed"`, `app/settings-form` drops the rest in
  `htmx:configRequest`, and the save writes the keys a request carries and no others. A tab
  left open therefore never writes its stale values over a change made in another tab or
  through `/settings/save`.

Enforced: `SettingDefaultsStoreTest`, `SettingsSaveControllerStoreRoutingTest`,
`SettingsKeyOwnershipTest`, `SettingReadMustUseRegistryDefaultRule`,
`SettingReadMustMatchItsStoreRule`, `TunableConstOwnershipTest`,
`SettingsPageTest` (registry↔view advanced markers, both directions, and the changed-settings
form attribute), `AdvancedSettingsVisibilityTest` (a section left standing over hidden rows,
and a payload that changes with the switch).

### "Automatic" settings — the app sizes it for this machine

A key whose registry row carries `auto => true` may store the string `SettingsRegistry::AUTO`
instead of a value, meaning derive this here. It is used for the settings whose right answer
depends on the box or the library rather than on taste: `mediainfo_workers`,
`library_cache_size_mb`, `scan.parallel_enrichment_processes`, `tasks.max_parallel_workers`,
`general.timezone`, and `library.long_names`.

- There is one resolver, `App\Config\Automatic\AutomaticSettings`. It is the only place the
  sentinel becomes a value, and the settings page resolves through it too. A page that
  computed its own "currently N" would be a second implementation of the rule, free to drift,
  with the drift invisible because the page is the only place anyone checks.
- The sentinel is checked before the type, everywhere. `Cast::toInt('auto')` is `0`, and 0 is
  a plausible worker count and cache size that every clamp downstream accepts, so a missed
  guard says nothing. It is guarded in `Config::applyGlobalRuntimeSettings()`, in
  `SettingsRegistry::intBoundError()`, in
  `SettingsSaveController::normalizeSettingValueForConfig()`, and in both bundle sections'
  `coerceForConfig()`. `SettingsRegistry::defaultInt()` throws on an auto-capable key rather
  than answering 0.
- It survives a settings bundle verbatim, which is why it is a word rather than the number it
  resolved to. A bundle carrying `mediainfo_workers: 8` from a 32-core server pins 8 workers
  onto a 2-core NAS, and one carrying `"auto"` re-derives on arrival.
- Absent means the registry default, which for these keys is the sentinel, so an install that
  never configured the key gets Automatic, including on upgrade. A read site that uses an
  empty-string sentinel, such as `LogClock`, treats `''` as Automatic too, or one setting
  produces local times on screen and UTC in the log.
- It is bound at both ends, and the common case is the historical default. An automatic
  setting that can run away is worse than a fixed one, because nobody chose the value it ran
  away to. The bounds and coefficients live on `SettingsRegistry` with the measurements that
  produced them.
- Show the derivation rather than the value alone. "Automatic" with a bare number looks the
  same as a hardcoded default the user cannot see. `AutomaticValue` carries a sentence, such
  as "32 CPU cores ÷ 2, capped at 8", and the UI prints it.
- Size against `HostResources::effectiveCpuCount()` rather than `cpuCount()`, because the
  latter is a host figure and a container pinned to 2 CPUs still reports all 48.
- A `db`-backed `int` key can never be auto-capable, because
  `AppSettingsRepository::castValue()` casts on read, so the sentinel would become 0 before
  any reader saw it. `AutoCapableSettingTest` fails the build on that combination.
- The form control is a hidden sentinel and a number input sharing one `name`, with exactly
  one enabled. JavaScript reads and writes it through `automaticFieldOf()`,
  `automaticFieldEffectiveValue()` and `applyAutomaticFieldValue()` in
  `settings-automatic.js`. A plain `{name: value}` map keeps whichever input came last and
  reports a difference that is not there, and `input[type=number].value = "auto"` is
  sanitized to `""`, which posts an empty setting.
- A derived value is derived from a measured input, and an input that changes while a
  process runs is measured again rather than latched at boot, because these processes live
  for weeks. `library_cache_size_mb` is 16 MB on every machine and follows neither the
  memory nor the library size, because no ceiling from 16 MB to 400 MB moves the folder
  view's timing on a large library, while each web worker holds a cache of its own. An
  input that does depend on library size counts the rows. `sqlite_stat1` is the wrong source, because it
  records how many rows an index sampled for the planner.
- A small machine is served by these Automatic values and never by a low-power switch. A
  switch that overrides other settings gives each of them a second owner. Each Automatic
  value reads the effective CPU count and memory, cgroup limits included, and a change to
  one is proven on a machine with 2 cores and 2 GB of memory.

Enforced: `AutoCapableSettingTest`, `AutomaticSettingsTest`, `HostTimezoneTest`,
`MainDatabasePageCacheSizingTest`, `tests/js/settings-automatic.test.js`,
`tests/js/settings-defaults.test.js`.

---

## Task options — three tiers, one owner

A task's knobs are options, declared on the task and set per run. They are not constants in a
method body, not `config.json` keys and not `app_settings` keys. See
[TASK_ENGINE.md "Task options"](TASK_ENGINE.md#task-options).

There are two kinds. A master option means the same for nearly every batch task (`dry_run`,
`skip_processed`, `delay_seconds`, `include_extensions`), is declared in `MasterOptions::SCHEMA` with an
`OptionSpecRegistry` spec, and reaches a run through the `App\Config\Cli\RunOptions` getters.
Adding one is a real decision, because it appears on every task's panel, and a master field
with no `OptionSpec` renders and does nothing. A task option belongs to one task or family, is
declared in the task's own `#[Task(optionsSchema: …)]`, and reaches the task only through
`TaskRunOptions::get()`.

The precedence chain runs lowest to highest, and a tier only ever overrides the tiers below
it:

1. Engine baseline (`CliOptions` initializers)
2. Master defaults (`app_settings` `tasks.default_*`), applied at hydration and never in a
   getter, because a getter-time overlay lets a lower tier beat the Start-Task panel
3. Task attribute (`#[Task(defaults: …)]`)
4. Preset options (merged by `TaskHandler`)
5. Per-run options (the panel, the API, a webhook, the CLI `--option`), where an explicit CLI
   flag beats everything through `cliOverrides`.

Never invent a default for a tier the task did not speak to, because a fabricated tier-3
default overrides the user's tier-2 setting, and tier 1 already answers what happens when the
task says nothing. Enforced: `TaskOptionPrecedenceTest`, `TaskOptionSchemaContractTest`.

Finished Output is the one exception: between tiers 2 and 3 the stricter value holds, so a task that
declares its own is never less strict than the setting. A task that writes a new version of a file
declares `stagesOutput`, so the version can wait in Staged Files, and one that may not is named with
its reason in the list of `TaskStagesItsNewVersionsInventoryTest`, which fails for any other. See
[TASK_ENGINE.md "Staged output"](TASK_ENGINE.md#staged-output).

`TaskOptionApplier` is the single merge point used by both front doors. `RunOptions`, the
master options, and `TaskRunOptions`, the task options, are both DI singletons holding per-run
state, so read them live at use time and never latch a value in a constructor. A task gets
`RunOptions` as `$this->runOptions` from `ProvidesCommonServices`, and anything else injects
it. `Config` is the installation's config and does not answer about a run.

To add a task option, write a `public const` default on the task referenced by both the
`#[Task(defaults: …)]` entry and the read (one source or they drift; hardcoded system tasks
hang their numeric defaults on named `SettingsRegistry` consts rather than a bare literal in
the `TaskRegistry` registration body). Then add an `optionsSchema` entry with an explicit
`type`, `label`, and `description`, plus `min`, `max`, and `unit` where they apply. A list
option is a `tag-input`, or an `ordered-list` when its order matters, and the Run Task panel
draws either as a chip field. A calendar date is a `date`, which the panel draws as a date
picker and a launch keeps as `YYYY-MM-DD` or blank. An option is never keyed `files` or
`directories`, because the run reads those as the paths to process, and
`TaskOptionSchemaContractTest` refuses one. A list drawn from a known vocabulary, such as languages,
subtitle formats, or extensions, also names its value catalog with
`'suggest' => ValueCatalog::SubtitleLanguage`, so the field offers those values from a menu.
A new vocabulary takes a case in `App\Core\ValueCatalog` and a provider in
`App\Web\ValueCatalogs`, and `TaskOptionSchemaContractTest` refuses a language or extension
list that names none. An option that holds row IDs of this installation declares what they are IDs of
with `RowReference::KEY => RowReference::Library`, so a settings file carries what they name, and the
same test refuses one that does not. A person then picks by name, one row for a `number` and several
for a list, and a page shows the names. A `number` of row IDs is 0 where it names none, so it declares
no `min` above 0. Then read the option through `TaskRunOptions`, injected into the
task. Then write a pinning test plus one mutation-checked behavioral test per option. A field
whose choice has a consequence a reader must see before choosing states it in `warning`, one
sentence that every reader of the description shows after it, behind the warning icon. A field
whose choice raises a question a help page answers names it in `help`, as
`['topic' => 'subject:rename-keeps-watch-history', 'label' => 'Why keep watch history?']`, and the
Run Task panel ends the description with that question as a link, while a page claims the topic at
the heading that answers it, as docs/HELP_PAGES.md says of `LearnMore::html()`. A field
may name a `heading` to be grouped under in the Run Task panel, and `folded: true` puts it in
the panel's closed Advanced fold of options most runs leave alone. A required field never folds.
A field another step of the launch already decides, such as a scan's library scope that the
folder step sets, declares `showInTaskPicker: false`. The panel leaves it out, while the API
lists it and a launch still accepts it. A number whose 0 means something of its own names that
meaning in `zero_label`, as every time limit declares `MasterOptions::UNLIMITED_LABEL`, so the Task
Monitor, Run Task's summary line, the field's unit chip, and the task's page on the website say No
Limit rather than 0 seconds.
A field whose value is not for a person to read, such as Export Table View as CSV's query string,
names in `shown_as` the option that holds it in words, and the Task Monitor shows those words in
its row when the run carries them and gives the named option no row of its own.

Layering: `App\MediaProcessing` has zero imports of `App\Tasks`, so a task reads its own options
and hands the pipeline a plain value object. Never inject `TaskRunOptions` into a processing
service. The first import upward is usually a small helper that lives under `App\Tasks`
only because its first caller did, and once the namespace is imported the option object
follows. A shared helper moves down to the lowest layer that uses it. Enforced: `LayerDependencyMustPointDownRule`, which puts `App\MediaProcessing` in a layer
below `App\Tasks`. See [Layers](#layers).

- A task never reads a time-limit option or calls `set_time_limit()`. `TaskDeadline` owns
  the clocks, command budgets, and stop reasons. See [Task engine time limits](TASK_ENGINE.md#time-limits).

These traps catch a new option:

- A `number` field is `Cast::toInt()`d unless it declares a fractional `step`, so a `0.025`
  default with no step runs as `0`. Declare the step whenever fractions are meaningful.
- `getStringList()` falls back to the default when the result is empty, and lowercases, so if
  "cleared" is a real answer or the values are case-sensitive, use `get()` and normalize
  yourself.
- `Result::dryRunNoOp()` carries status `NoOp`, so a dry-run test asserting only `isNoOp()`
  asserts nothing. Also assert `assertFalse($result->isDryRunNoOp())` where relevant.
- Attribute arguments are constant expressions, so `self::CONST` works and a function call does
  not.
- Match a track language against a language option with `LanguageMatcher`, never
  `in_array`, `str_starts_with`, or `substr($lang, 0, 2)`. `matches()` answers for a track
  and `sqlCondition()` builds the same test for a query-mode prefilter, so the two agree.
  `en` covers `eng`, `en-US`, and `en-GB`, `en-US` covers only itself, and a blank tag reads
  as `und`.

### Renaming an option, a value, or a default

A saved set of options is never rewritten by a schema step. A preset, a schedule, a trigger, a run
in the queue, a run in the history, the presets a run kept, the defaults a run recorded, a settings
file, and a preset string all hold options under the names they were saved with, and
`SavedTaskOptions` reads each one through what the option declares it was before, with the
declaration words `TaskOptionHistory` names:

- An option that takes a new name declares the old one in `earlier_keys`, as `SAME` when the value
  carries over, `NONE` when it means nothing now, or `['on' => <value>, 'off' => <value>]` when a
  switch becomes a choice, as Finished Output declares the Auto-accept Output switch.
- An option that goes away is declared with `NONE` in the `earlier_keys` of an option that stays, so
  a saved set that holds it is read without it, and no preset or settings file that holds it lists a
  problem. Split Evenly When No Break Is Found declares Search for Weaker Signs this way.
- An option that stops taking a value declares it in `earlier_values` with the value it reads as now.
- An option whose default changes raises `TaskOptionHistory::VERSION` and declares the old default in
  `earlier_defaults` with that version and with `FOLLOW` or `KEEP`. A value a person chose is never
  changed. `FOLLOW` drops the old default from a set saved before the change, because the Run Task
  panel saves every value it shows, so nobody chose it, and the set takes the new default. `KEEP`
  gives the old default to a set saved before the change that leaves the option out, so a saved
  preset or schedule goes on doing the work it did. A change that alters what a saved preset or
  schedule does when it runs is the maintainer's decision, made with the case before it is written.
- A task that changes its own default of a master option in `defaults` declares the old default in
  `sharedOptionEarlierDefaults` on its `#[Task]`, keyed by the master option, with the same version
  and `FOLLOW` or `KEEP`, because the master option kept its default for every other task. Fix
  Subtitle Files declares Required Extensions this way, `srt` before version 1.

A run that started or finished is read with `asRan()`, which applies the earlier names and values
and no changed default, so the Task Monitor and the history show the values it ran with. Every
writer stores the options under the current names with `options_version`, and an earlier name is
never given to an option again. A schema step after 348 that names a stored option or a task name
fails `SchemaStepsLeaveTaskNamesAndOptionsTest`, which also refuses an insert of saved options that
saves no version, and `TaskOptionHistoryTest` holds every declaration to the options and values the
option has. [TASK_ENGINE.md "Saved options across versions"](TASK_ENGINE.md#saved-options-across-versions)
covers the reading.

---

## Task identity

A task is identified by its key in storage and on the wire, by its class in code, and by its
label for people. The key is eight lowercase hexadecimal characters with at least one letter.
The database, the webhooks, the API, and the real-time payloads carry it, and nothing else
names a task there. The handle is the label in kebab case, which the command line and the log
file names take.

A key is minted with `php tools/new-task-key.php "<task name>"` and never edited.
`tools/task-keys.json` records every key ever issued, and a retired key is never issued again.
A user task declares its key in `#[Task(key: …)]`, a system task in its `TaskDefinition` in
`TaskRegistry`, and a media server's two Get Latest tasks in `updateTaskKey` and
`syncTaskKey` on the type's `ConnectionTypeDescriptor`.

Code never spells a key, a handle, or a retired ID. PHP asks `TaskRegistry::keyFor()` with the
task's class, and a scan task through `scanKeyFor()` with its scan preset. JavaScript reads a
key from the `#task-keys` map the layout renders from `TaskKeyRoles`, through `taskKey(role)`,
and a role names a concept rather than a task. A behavior that depends on which task runs is
a field on the task's definition, never a test of its name. A rename then changes one label
and nothing else. [TASK_ENGINE.md](./TASK_ENGINE.md#task-identity) lists every task's label,
handle, key, and class.

Enforced: `TaskKeyMustNotBeSpelledRule`, which reads the keys from the lock and allows only
the three declarations, `TaskRegistry::RETIRED_KEYS`, the migration steps, and the schema. `NoRetiredTaskIdLiteralsTest`
fails on a quoted retired ID in `src/` or `web/assets/js/`, apart from the literals on its
allowlist that are other words. `TaskKeysLockTest` holds the registry and the lock to each
other.

### Task names

A task's name says the problem it fixes or the thing it finds, not the area it works in. Fix
AAC 5.1 Channel Layout names its problem, and Fix Audio would claim every audio fix the
catalog will ever hold. A name that still fits a task nobody has written stays until that
task is added, and the branch that adds it narrows the older name.

A name starts with a verb from the table, and a verb has one meaning. A task that does a new
kind of thing adds its verb with that meaning. A verb that means what a listed one means is
not added, and the task takes the listed one.

| Verb | Means |
|---|---|
| Accept | Installs output a person approved in Staged Files |
| Add | Gives a service or a file something it lacks |
| Ask | Asks a connection to act on its own data |
| Back Up | Copies the app's own data to keep it safe |
| Change | Changes where the library is, and every stored path follows |
| Check | Decodes or reads a file's content to test it, and lists the files that fail |
| Check for | Asks whether something new is available |
| Clean | Takes unwanted text out of subtitles |
| Clean Up | Deletes what the app or a task left behind |
| Clear | Deletes what a connection supplied |
| Compress | Shrinks the app's own files into compressed archives |
| Convert | Writes media in another format or container |
| Copy | Copies files into another folder |
| Cover | Hides part of the picture under an overlay |
| Delete | Takes a title out of the library |
| Edit | Changes a file's tracks to a plan |
| Embed | Puts separate files into a media file: subtitles into a video as tracks, or a cover image into a music file |
| Empty | Deletes trash copies for good |
| Export | Writes a file to take out of the app |
| Extract | Copies tracks out of a video into files of their own |
| Fetch | Asks a metadata provider for what Tabularr does not hold yet |
| Find | Lists files by what the library knows of them, and changes none |
| Finish | Completes the work an earlier run left owed |
| Fix | Changes a working file so a player handles it |
| Get Latest | Reads a service again for every title in scope |
| Get Recent Changes | Reads only what a service says changed since the last run |
| Import | Brings files from outside the library into it |
| Install | Downloads and installs a program |
| Join | Joins the parts of one film or episode into one file |
| List | Lists the files the library holds or held, from its history, without judging them |
| Lock | Holds a value on a media server against its refresh |
| Look for | Asks a service and a media server to read a title again, so a choice they now offer shows |
| Mark | Records what something is: a person's decision on what a page of Tabularr lists for review, or a track's role, such as commentary, in its file |
| Measure | Records the sizes of folders |
| Move | Moves files into another folder or the trash |
| Name | Titles each track of a file from what the track holds |
| Optimize | Compacts the databases |
| Prune | Deletes history past its retention |
| Purge | Deletes for good what the scans recorded about a library, a path, or the files no library claims |
| Re-read | Reads what the library already holds again, from scratch |
| Read | Reads what the library lacks |
| Rebuild | Works out stored statistics or metadata again from their source |
| Record | Writes the records the app owes |
| Remove | Takes tracks, tags, files, or folders out |
| Remux | Writes a file again in its own container without re-encoding |
| Rename | Changes the names of files or folders |
| Repair | Makes a damaged file whole, so a tool reads it right |
| Replace | Puts other characters in place of some in a name |
| Restore | Puts a saved copy or state back |
| Retime | Moves or stretches subtitle cues in time |
| Save | Writes state to a file the app reads back |
| Set | Sets one value on a media server or a media manager, or in a file's name, header, or tracks |
| Shorten | Shortens names |
| Show | Shows a value for every file, without judging it |
| Split | Splits one file into several |
| Sync | Exchanges changes in both directions with a service |
| Trim | Cuts what runs past the video |
| Unlock | Releases a value Lock held |
| Update | Works out a figure the app keeps again |
| Upload | Receives files a browser sends |
| Write | Writes a file beside the media, or tags into a music file, for another program to read |

The names of one family say how its members differ. A task on the tracks inside a video says
Embedded, and its twin on separate files says Files, as Fix Embedded Subtitles and Fix
Subtitle Files do. A task that works on one service names it, as Rename Files in Media
Manager does.

A category holds the tasks a reader looks for under it. A task that changes one kind of track
sits in that kind's category, Audio or Subtitles, a task that removes or edits tracks of
several kinds sits in Edit, and Fix holds the fixes to a whole file.

Enforced: `TaskNameVerbsTest` reads the table, and fails on a label that starts with no verb in
it, on a verb no task uses, and on two labels that differ only in case or spacing. The names
that are not verb phrases are on its list, each with its reason.

A rename of a task changes its label and needs no schema step, because a name Tabularr made from
the label stores the text around it rather than the label. A preset saved with no name is
`Preset - <label> - <time>`, a schedule the scheduler seeds is `<label>`, and a trigger the wizard
names is `<source>: <label>`, numbered from 2, and each row stores its kind and the text before and
after the label in `name_kind`, `name_prefix`, and `name_suffix`. `GeneratedNameSync` writes the
name with the label the task has now when the web server and the background runner start, and a
name another row of the same task already holds stays until that name is free. A name a person gave
stores no kind and is never changed, and editing a generated name makes it the person's. A schema
step never renames a stored name, which `SchemaStepsLeaveTaskNamesAndOptionsTest` holds.

A task does what its name suggests by default, and nothing more, so a person who reads its name on
the Status page or the Task Dashboard knows what a run did without wondering which options were
on. The measure is what a person who reads the task's name expects, not how much work a run does.
An option that makes the task do more than its name suggests is off by default and sits in the
Advanced section of the task's options, as a field with `'folded' => true`, and a shared run
option that does more than the name suggests, such as asking the connections to rescan, follows
the same rule. An option that makes the task deliver what its name suggests is on by default,
even where it costs work the person does not see. Exact Cuts of Split Multi-Episode Files is on,
though it re-encodes a few seconds at each cut, because a person who splits a file expects each
episode to start where it starts and does not know that a copy can only start a part on a
keyframe, so on is what the task's name promises. Work of a new kind is a task of its own, whose
name says it. The exceptions are the tasks a dialog of their
own drives, such as Edit Tracks and the Bulk Rename dialog, which do what the person chose there.
Rename from Template shows both halves: its Rename Title Folders option is off and folded, and
Rename Title Folders from Template is the task that renames folders by default.

`TaskDoesWhatItsNameSaysTest` holds each option it lists to its default and to the Advanced
section, those that do more than the name suggests off and those the name promises, Exact Cuts
among them, on. Not enforced beyond that list: the Advanced section also holds options that tune
how a task does its own work, many of them on, and no field tells such an option from one that
makes the task do more than its name suggests, so a check would have to guess.

---

## Script tasks — the public set

A script task is one file the user puts in the data root's `tasks/` folder, and it names only
PHP built-ins and the classes marked `#[ScriptTaskApi]`. That set is the public set. A class
joins it with the attribute and a one-sentence reason a script author needs it, in the same
commit. Until the first release the set changes freely, and from then on as
[SCRIPT_TASKS.md](SCRIPT_TASKS.md#the-public-set) says.

`ScriptTaskFileShape` checks a script's tokens on the user's machine before anything loads
it, because PHPStan never runs there. A folder of the repository that holds to the same set
is listed on `ScriptTaskApiOnlyRule`: `examples/script-tasks` and `src/Tasks/User/Find`. The
Find tasks reach the library, the media managers, release names, and MediaInfo conditions
through the narrow services in `App\Tasks\Facts`, which are in the set.

Enforced: `ScriptTaskApiOnlyRule` over its folders, and `ScriptTaskApiInventoryTest`, which
holds the marked classes to its list.

---

## Media Table control state (`MediaControlRegistry`)

Every Media Table control (view mode, presets, library, search, path, page, …) is declared
once in `MediaControlRegistry::descriptors()`; persistence is DB-only (`media_table.last_*` in
`app_settings`, with no cookie layer, and do not reintroduce one). Server and JS iterate the registry:
adding a control = one descriptor (+ a `MediaQueryState` arm if it maps to a query property),
never new load/save plumbing. Full reference (scopes, state flow, checklist, gotchas):
[`MEDIA_CONTROL_REGISTRY.md`](./MEDIA_CONTROL_REGISTRY.md). Read it before changing state code.

Every control is a place, a lens, or a view setting. A place says where the table looks, a
lens says what it looks for, and a view setting says how the result is shown. Clearing
treats each kind by its own rule, so a lens never clears a place and no filter action clears
a view setting. Read
[`MEDIA_CONTROL_REGISTRY.md` "Places, lenses and view settings"](./MEDIA_CONTROL_REGISTRY.md#places-lenses-and-view-settings)
before changing what any control clears.

Ad-hoc filtering goes through `temp_filters` (preset-shaped rules, decoded by
`TempFilterRuleParser`, AND-merged by `MediaFilterRuleResolver` into the single
`MediaQueryState::$filterRules` list every consumer already reads). Never a parallel
"temporary rules" field. See [FILTERS.md "Temporary filter"](FILTERS.md#temporary-filter).

Enforced: `MediaTableStateMustUseRegistryRule`.

---

## ProcessOutcome — one resolution + orthogonal effects

`ProcessOutcome` answers two independent questions, which
[TASK_OUTCOMES.md "Resolution and effects"](TASK_OUTCOMES.md#resolution-and-effects) covers:

1. The execution resolution, which is exactly one `ItemResolution` per return path:
   `Evaluated` when the task logic ran, `Skipped` when it was intentionally not evaluated
   after entering the task, and `Failed` for an item-level error, which usually means
   returning a failure `Result` and letting the orchestrator record it. The terminal accounting
   invariant is `total = evaluated + skipped + failed`. Discovery scope sits outside it:
   `jobs.scope_file_count` counts the files found before the input rules, and `result_total`
   starts after them, so a file rejected before candidacy has no `ProcessOutcome` and did not
   match the input rules rather than being `Skipped`.
2. The effects, of which there are zero or more, valid only on `Evaluated`: `changed` when the
   task's intended durable change was accomplished, `matched` when a finder condition was true,
   `wouldChange` on a dry run, which is mutually exclusive with `changed`, and `needsUpdate`,
   which rides with `changed` and means a Servarr rescan should follow. The absence of any
   effect on `Evaluated` is worded by the task's result profile, and the file's report says
   why, as [File reports](#file-reports--every-result-says-what-happened-to-the-file) requires.

   `changed` requires evidence, and the evidence says where the change landed. Either a
   recorded `FileReplacement` / declared `OutputFile` (the output-identity contract), or at
   least one `MetadataChangeFact`, meaning a Servarr tag, a corrected field, or a written
   sidecar, recorded via `ProcessOutcomeBuilder::recordMetadataChange()`, which sets `changed`
   on an evaluated outcome. Facts survive a failed outcome without effects because an
   accepted change remains true after a later failure. A skipped outcome drops its facts.
   There is no second effect flag for non-file work, because whether the task accomplished
   its intended change is one question, and splitting it would make every consumer ask whether
   a file changed, or the other thing happened, or both. A fact is written as one durable
   `media_file_events` row per change (`kind` = the `MetadataChangeKind` value), so
   file history can still say what happened after the job row is pruned. Never record a fact
   for a dry run (use `wouldChange`), an already-satisfied state, or a failed attempt.

Prefer the named constructors (`::unchanged()`, `::changed()`, `::matched()`, `::wouldChange()`,
`::skipped()`, `::failed()`) or `ProcessOutcomeBuilder` for accumulation, each with its report.

- The result profile is declared rather than inferred. Each task declares a
  `TaskResultProfile` (`Mutation`, `Finder`, `Metadata`, `Inspection`, or `System`) through
  `#[Task(resultProfile: …)]`, and `mutatesFiles` is only the file-concurrency classification.
  `Inspection` means strictly read-only. A task that writes anything, a tag, a Servarr field,
  or a sidecar, is `Metadata`, and declares the participle its result is worded with, so
  `#[Task(changeVerb: 'tagged')]` gives "3 files tagged". `changeVerb` is optional, and an
  empty one resolves to `modified` for Mutation and `updated` for Metadata. Set it when the
  generic word would mislead, as with `copied`, `moved`, or `renamed`. A Finder declares
  `resultWords` instead, as `['match' => 'Untracked', 'not_match' => 'Tracked']`, and those
  words name its rows in the Result column and count them in "12 untracked of 3,600
  checked". An omitted word is Found, Related, or Not a match. A Finder whose match word is a
  noun also declares `none`, as `'none' => 'No skips'`, because a run that found nothing
  otherwise reads "None skips", and the singular and plural it counts in, as
  `'noun' => 'skip', 'nouns' => 'skips'`, because its count otherwise reads "1 skips". The optional `processedVerb`,
  which defaults to `checked` on a Finder and `processed` elsewhere, is only the
  examined-but-not-accomplished half, and never the accomplishment verb, or a running copy
  would claim files it has not copied yet. A wrong profile reads as a no-op, as when an
  Inspection-profiled run that wrote Servarr tags reports "1 file processed".
  `TaskRegistryTest` fences the Metadata set and the Mutation tasks that override the verb,
  and `TaskResultWordsContractTest` keeps `changeVerb` off a Finder.
- Terminal status has one owner. `TaskWorkerService` derives the terminal `JobLifecycle` from
  the returned `TaskRunSummary`, as `completed` or as `completed_with_errors` when items
  failed, and calls `markFinished()` exactly once, where the first terminal write wins. A run
  that finalized normally is never wholly `failed` for a few item failures. `BatchTaskFinalizer`
  only flushes logs and returns the summary, persisting no counts and marking nothing finished.
- The run's closing sentence rides on that same payload, and the worker emits it. `execute()`
  returns a `TaskOutcome`, which is a counts-derived `TaskRunSummary` or a `SystemTaskOutcome`
  carrying a system task's own sentence. The worker publishes one terminal progress event
  carrying `terminalMessage()`, which is what `jobs.latest_log_line` and the dashboard show. A
  task does not emit its own terminal event, because the worker's lands after it and overwrites
  the task's message. Returning a payload-less `Result` leaves the user "Task completed."
  instead of what the task did.
- The persisted `jobs.result_*` columns are the canonical counts, and a count that matters gets
  its own column through `SchemaMigrator` rather than being folded into another bucket.

Enforced: `ProcessOutcomeEffectInvariantsRule`.

### File reports — every result says what happened to the file

Every per-file result carries a `FileReport`, and the task monitor shows its summary under
the file. A file the task looked at and left alone says why, so no result is a silent
default. [TASK_FILE_REPORTS.md "The contract"](TASK_FILE_REPORTS.md#the-contract) holds the
contract.

| Result | The report says | Built with |
|---|---|---|
| Evaluated with no effect ("No change", "Checked") | Why nothing changed, or what the check measured | `ItemResult::unchanged()` |
| Changed, metadata changed | What changed: the tracks, the container, the sizes, the cues, the rule behind a rename, the fields written | `ProcessOutcomeBuilder::report()` |
| Matched | What matched and the measured value against the threshold. A Check task names the problem it found | `ProcessOutcomeBuilder::report()` |
| Would change | The report a real run would write, worded with "Would" | `markWouldChange()->report()`, never `Result::dryRunNoOp()` |
| Staged, rejected | The task's report, which Staged Files shows. Accept keeps it and adds the decision, and Reject leads with the decision | `StagedDecisionReport` |
| Skipped | The reason, one of `FileReport::REASON_*` or the task's own | `ItemResult::skipped()`, `skippedItem()` |
| Skipped read only, deferred | The refusal, or the program that holds the file | The engine |
| Failed | The cause on the first line, and a path, an ID, or a tool's output after it | A failure `Result`, which `FileReport::failure()` reads |

- A no-op from shared code never reaches the monitor bare. The shared code returns a typed
  outcome naming what it left and why, as `SubtitleConversionOutcome::$left` does, and the
  task words it. A shared failure is wrapped in the task's own cause with `->withCause()`,
  and the report shows the cause chain as output.
- The engine words its own refusals: the mutation claim, the file-in-use check, the read
  only check, and the time limits. A task returns those Results as they are.
- A failure's first line is fixed text, so the failures box groups files by it. "Could not
  read the subtitle tracks" groups, and "Failed to read /tv/Show/ep1.mkv" never does.

The wording follows [Prose — text the user reads](#prose--text-the-user-reads). A summary is
one fact in sentence case, with no trailing period, no path, and no log voice such as
"Skipping.", "Successfully", or "Failed to". It leads with what happened, or with the fact
that stopped it: "Converted 2 ASS subtitles to SRT", "No English ASS subtitle", "2 ASS
subtitles are styled; Convert Styled ASS Tracks is off". A count carries its noun through
`CountFormatter`. An option is named by its label in the Run Task panel, followed by "is
off" or "is on". A tag label is a short phrase such as "Converted", "Styled", or "Already
clean", and each tag names one thing, a track, a tag, or a field. A dry run says "Would" with
the same words. A Find report puts the measured value beside its threshold, as "Bitrate
2.1 Mb/s, under 3 Mb/s".

A tag row names its `FileReportTagTone`, which `FileReportDetail::tags()` requires, and the
tone sets how the task monitor and the Staged Files changes view draw it. `Removed` and
`Added` are what the run took out or put in, `Changed` is what it rewrote, renamed,
converted, or cleaned, `Kept` is what it looked at and left under the row's reason, `Found`
is a problem a Check flagged or the value a Find matched, and `Fact` is context such as the
languages a file holds or the rule behind a rename.

Enforced: `TaskResultMustCarryReportRule`, whose allowlist in `phpstan.neon` names the
tasks that have not adopted yet and shrinks as they do.

### Skip reasons — declared on the task

A task's own reason for leaving a file as it was is a string constant on the task, so its
manual page lists every reason the task monitor can show. The constant carries `#[SkipReason]`
with one Markdown sentence that says when the task gives it, and the task builds the reason
for one file with `TaskSkip::of()`. A value the reason names, such as a track number or a
language, is a `{name}` placeholder filled by the named argument of the same name, so the
report stays specific.

```php
#[SkipReason(when: 'The file holds fewer than two episodes, as the library scan recorded them.')]
private const string TOO_FEW_EPISODES = 'The file holds {episodes}';

return ItemResult::unchanged(TaskSkip::of(
    self::TOO_FEW_EPISODES,
    episodes: CountFormatter::withNoun($count, 'episode', 'episodes'),
));
```

- `ItemResult::unchanged()`, `skipped()`, `skippedReason()` and `skippedFile()`,
  `ProcessOutcome::unchanged()` and `withReport()`, and `skippedItem()` take a `TaskSkip`
  wherever they take a report. A `TaskSkip` carries details through `withDetail()`.
- A reason the task gives because something stopped the work it would have done, such as a name
  that is taken or a container it cannot write, says `blocked: true`. A reason that comes from an
  option the person set, or for a file that needed nothing, says nothing. A fault found in the file
  and left says `blocked: true` either way. The task monitor and the table's rows draw the two apart.
- The reason follows "File reports" above: sentence case, no trailing period, one fact. An
  int value prints as a count, and a count with its noun goes through `CountFormatter`.
- The reason is the cause, because the reason is the line the task monitor highlights. Where
  every part of a file is left for the same cause, that cause is the reason, with the parts'
  lines and the step to take below it, which `TaskSkip::fromNotes()` builds from the task's
  `SkipNote`s. A cause the person can act on, such as a tool, a model, a connection, a key, a
  setting, or a permission that is missing, is the reason itself, and the step says where to mend
  it. A general reason stands only where the parts give different causes, and then it says how
  many parts and how many causes, as "{count} image-based subtitle tracks cannot be converted,
  for {reasons} different reasons". `SkipHeadlinesNameTheCauseTest` reads every declared reason of
  every task.
- The constant sits on the task, on a parent the task extends, or in a trait it uses,
  because `tools/export-task-catalog.php` reads the class and its parents with their trait
  constants. A reason a shared service gives, such as the subtitle cleaner's no-op, is
  declared by the task that turns it into a result. A service shared by many tasks answers
  with a value instead, and a trait declares the reasons and turns the value into the
  result, as `SkipsFilesOffThePlan` does for the Edit Subtitles plan admissions.
- The engine's own reasons stay `FileReport::REASON_*`, and the export lists the ones a
  task's declarations make possible. A script task may still pass text.

Enforced: `TaskSkipReasonMustBeDeclaredRule`, with no pending list, so any task that gives a
reason as text fails the build. The engine words its own reasons as `FileReport::REASON_*`
and is the one exception.

---

## Output-file identity — install through `FileInstaller`, never declare a replacement

When a `mutatesFiles: true` task rewrites a file, the file may be renamed.
`TaskRunFile::realPath` is the immutable input identity, used by the locks and the history keys,
and the post-install path is captured or the rename is lost, leaving a dead DB path and
chained tasks that discover 0 files. See
[FILE_TRANSFER.md "The install and the output identity contract"](FILE_TRANSFER.md#the-install-and-the-output-identity-contract).

- Content replacement, meaning an install or a rename, is never declared. Every install and
  rename goes through the single choke point `FileInstaller`, with `installNewVersion()` and
  `renameInPlace()`, which performs the safe swap, renames the sidecars, and records a
  write-once typed `FileReplacement` on the `TaskRunFile`, where a second write is allowed only
  when chaining from the current installed path. `OutputFileReconciler` derives the DB lineage
  from that record.
- Move, Trash, Add, and AddIndependent are declared through `OutputFile`, because the task knows
  the destination: `::Move` when the path changed in-library, `::Trash` when it was removed to
  trash, `::Add` for a produced sidecar sharing the source's identity, and `::AddIndependent`
  for distinct media that resolves its own identity through `LiveFileRegistrar`, such as a
  split episode. Pick between Add and AddIndependent by asking whether the new file shares the
  source's identity. `::MoveAuxiliary` carries a sidecar the rename took along, with its old
  path in `fromPath`, and the reconciler moves that sidecar's row when it has one.
  The outputs of a batch are written to the library when the batch ends. A task that renames many
  files in one batch calls `BatchContext::reconcileItem()` from `afterItemSuccess()`, so a run that is
  ended with its process leaves no renamed file the library does not know of.
  `OutputKind::Replace` does not exist.
- The runtime contract marks an item `errored` with "output-identity contract violated" when it
  is marked `changed` without a recorded replacement, a declared fate output, or a
  `MetadataChangeFact`, and likewise when a declared path does not exist on disk. A downstream
  no-op then becomes a visible, attributable error. The metadata clause is not a loophole, and
  is the same evidence rule as above: a Servarr tag or a written sidecar leaves the file's
  identity untouched, so there is nothing for the reconciler to transition, and demanding file
  evidence turned every tagged file into a run error.
- Readers use `TaskRunFile::getEffectivePath()` for the current on-disk location, and
  `getRealPath()` stays the immutable input path.
- A `mutatesFiles` task with its own `processItem()` calls `claimFileForMutation()` at the
  point it has decided a change will happen. The engine takes no per-file lock up front, so
  a task without the call runs its writes unserialized against other workers. A change that
  moves other files with the item passes them as `$alsoChanges`, so the claim holds them too,
  as TASK_ENGINE.md "Files that move along" says.

Enforced: `FileMutationMustUseInstallerRule`, which keeps the installer primitives inside
`FileInstaller` with the runtime check as the backstop, `MutatingTaskMustClaimRule`, and
`FileTransferMustBeUsedRule` one layer down (see below).

---

## Moving a media file — `FileTransfer` owns every byte

`App\Core\Files\FileTransfer` is the single owner of media-file moves, copies, trash hops,
and installs. `rename()` and `copy()` are not callable in `App\` outside an allowlist of
callers that do not move media files.

It is a rule rather than a convention because across filesystems `rename()` returns `EXDEV`
and PHP hides it, through its own copy in the plain-files wrapper on Linux and through
`MOVEFILE_COPY_ALLOWED` on Windows. A line that reads as an atomic directory-entry swap can
therefore be a 30 GB copy that nothing verified, nothing retried, and that leaves a partial
file under a real name when it dies.

- `move()` is the ladder: same-device detection first, never "try `rename()` and see", then
  either an atomic rename or a streamed copy into the destination folder's `.tmp/`, an
  `fsync`, verification, an atomic rename into place, and the source unlinked last.
- `copy()` is the same, staged and verified, with the source untouched.
- `rename()` is same-device only. A different device is a failure rather than a fallback,
  because this is for the renames where a copy would be the bug: the version-tag bump, a
  sidecar rename, an in-place edit's rename.
- `installNewVersion()` is the two-hop swap, ordered so the library never holds two live copies
  under real names and never holds none. It is callable only from `FileInstaller`, and so is
  `placeNewVersion()`, which places a join's output beside part 1 so that part 1 can go to the
  trash as the join's last move.
- `createDirectory()` makes every folder the app creates in a library, such as a move's
  destination, the trash, and `.tmp/`. A bare `mkdir()` there leaves the folder at the
  service's umask.
- `writeFile()` puts bytes the app produced into a file, staged in the folder's `.tmp/`,
  synced, and renamed into place. A bare `file_put_contents()` or `fopen()` beside a library
  file leaves it at the service's umask.
- `removeEmptyFile()` deletes a file the app emptied, and refuses one that holds anything.
- `rewriteInPlace()` writes over an existing file where it stands, for a file whose hard links must
  keep, and puts back what it held when the write fails.
- What lands outside the data root takes the permissions its folder implies, through
  `InheritedPermissions`: the folder's group, the folder's mode for a folder and that mode
  without the execute bits for a file, or the mode and group of the file it replaces. A
  library file that is only renamed keeps its own. A group or mode that cannot be set is named
  in the outcome and never fails the write.

Verification is one rule for every caller, with a cost proportional to the bytes moved rather
than to the task. A rename moves none and is verified by its own outcome. A stream copy hashes
the source as it streams past, which is free because it read every byte anyway, and re-reads
at most 8 MiB of the destination in sampled windows. `transfer.verify_full_hash` upgrades that
to a full second read and is off by default, and the sampled default's limit, a flipped byte
outside every window, is pinned by a test so nobody "fixes" it into a full read of every
file.

The allowlist in `phpstan.neon` does not mean "this call is fine", it means "this is not a
media file": config documents, log archives, downloaded tools, database staging. Each entry
carries its reason. `SqliteFileSwap` is the one to read first, because it depends on `rename()`
never becoming a copy.

The same holds for creating a file or a folder. `FileCreationMustUseFileTransferRule` keeps
`file_put_contents()`, a writing `fopen()`, `touch()`, `mkdir()`, `tempnam()`, `link()` and
`symlink()` out of `App\` except in callers that never create anything in a library. Each
allowlist entry says where its files go instead: the data root, the temp directory, a
library's `.tmp/` that `FileTransfer` places from, or a file rewritten in place. An external
tool's output path is outside the rule's reach, and it goes into an output temp folder.

Whether the app may write a folder is asked by a write. `DirectoryWriteProbe` creates a file,
syncs it, reads it back, and deletes it, because `is_writable()` answers from what the platform
believes: no for a folder on a Windows SMB share that takes writes, and yes for a read-only
mount that reported otherwise. `IsWritableMustNotDecideRule` keeps `is_writable()` out of `App\`
except where a no is tried again by a write, so that check only grows stricter.

Enforced: `FileTransferMustBeUsedRule`, `FileCreationMustUseFileTransferRule`, and
`IsWritableMustNotDecideRule`. See [FILE_TRANSFER.md](FILE_TRANSFER.md).

### A file's extension — `FileExtension` owns every read

A file that waits for its place, a staged output among them, ends in `.tabularr-part` after its own
extension, and a trash copy ends in `.trashed`, so the last extension of either name says nothing of
what the file is. `App\Core\Files\FileExtension::of()` reads the extension before either ending, and
every reader of what a file is reads it there: its format, whether it can be edited, played,
previewed, compared, or read for MediaInfo, its icon, and its category. A reader that must see the
ending itself reads the last extension on its own, because the ending is what keeps such a file
unread: the library scan's filter and walk, a folder listing that finds a library's own files, and
what decides which files a media server reads. So does a writer that takes a name apart to build
another, which keeps whatever ending the name has.

Enforced: `FileExtensionMustBeReadThroughItsOwnerRule`, whose allowlist in `phpstan.neon` names each
such reader with its reason.

---

## Reading a subtitle track inside a video — `EmbeddedSubtitleReader` owns every read

`App\MediaProcessing\Subtitles\Extraction\EmbeddedSubtitleReader` is the one reader of the
subtitle tracks inside a video. A task that extracts a track before it writes, the embedded text
cache, the Edit step, Staged Files, and the subtitle viewer all read a track through it, and no
other class builds a command line that extracts or streams one.

It is one reader because mkvextract and ffmpeg read a file from front to back to keep a few
megabytes of subtitle blocks, while an MKV's Cues give the place of every block of a subtitle track
that mkvmerge wrote. The reader reads such a track by its index, one small read of each cluster's
start and one of each block, where all of these hold for every asked track: the Cues place as many
blocks as the track's `NUMBER_OF_FRAMES` statistics tag counts, each place holds a SimpleBlock or a
BlockGroup of that track with one frame, the content encoding is none, zlib, or header stripping on
the blocks alone, and the codec is one it writes byte for byte as mkvextract writes it, which are
PGS, VobSub, SubRip, SSA, and ASS, each with the line ends mkvextract's `puts()` writes on the
platform and in the environment Tabularr runs it with. A VobSub track whose language or `.idx`
header it cannot write as mkvextract does, another codec, another container, and a clock that starts
far from 0 are read by the tool that read them before, over the whole file, so a caller never knows which way ran. Each read logs which way ran
and why.

The VobSub tracks of a DVD's VOB file are read by the reader's own `extractDvdTracks()`, because the
VOB holds neither their language nor their colors, ffprobe lists only those that start in its first
seconds, and mkvmerge lists none. `App\MediaProcessing\Subtitles\Dvd\DvdFolder` finds the IFO file of
the title set beside the VOB, checks that each navigation pack at the start of the VOB says it lies
where the IFO's map lists a unit of video, and gives each track its language and its colors.
`DvdTitleSetInfo` checks every offset of the IFO against the size of the file, because the file may be
damaged or made to do harm.

- A caller that runs a tool its own way, such as with a limit on what it writes or a stop when a task
  moves the video, hands the reader how to run it, and the reader builds the command line.
- A task that writes a new video still copies its subtitle tracks into it the way it did. The rule is
  about reading a track out of a video, not about copying one into a new one.
- A class that copies subtitle tracks into a new video, burns one into a picture, or reads a track of
  another kind with the same tools is allowlisted in `phpstan.neon`, each with its reason.

Enforced: `SubtitleTrackReadsGoThroughTheReaderRule`, which fails a class that makes a command line
of mkvextract with `tracks`, of ffmpeg with a subtitle stream selector of any input, a subtitle codec
option with or without a stream specifier, or a subtitle muxer, or of mkvmerge that copies the
subtitle tracks alone, outside the reader and the allowlist. It reads the whole class, its constants,
and the literal parts of interpolated strings, so a command made in one method and finished in another
is read as one.

---

## Scheduling — the scheduler enqueues, it never executes

- `AutomaticScheduleInterval` is the only resolver for automatic schedule intervals. The
  scheduler, seeder, schedule page, and bundle importer use its value and derivation.
  Automatic changes the day count and preserves the reference time. See
  [SCHEDULING.md "Automatic intervals"](SCHEDULING.md#automatic-intervals).
- `SchedulingDuty` (inside `bin/background-runner.php`) only reads due rows and fires
  `TaskHandler::launch()` (`trigger_source: 'schedule'`); the work runs in the normal
  task-worker subprocess. Never add task work into the scheduling tick.
- Every scheduled thing is a registered task, so to make something schedulable, add a system
  task rather than teaching the scheduler the work.
- There is one implementation of next-occurrence math, `ScheduleCadence`, whose catch-up-once
  semantics collapse an outage to a single run. Never compute "next due" elsewhere.
- Optimize Databases is a weekly schedule rather than a side effect. `optimize-databases`
  (`VACUUM` of every SQLite file the app maintains) runs from the seeded Optimize Databases
  schedule, every Monday at 00:30 before the overnight schedules, and from the Settings → Database
  button. It is never chained off adding or removing a library, a scan, a purge, or a large
  ingest, because those are the moments an exclusive lock on the whole file hurts most.
  Enforced: `DatabaseOptimizeLaunchSitesTest`.

One background runner at a time via the atomic `ProcessLeaseRepository` claim (role
`background`); `BackgroundSupervisor` relaunches a stale one. Scheduling shares that process
with the filesystem watcher. Each is a `BackgroundDuty`, and a duty goes dormant rather than
exiting, so neither can end the other. A service a duty needs only once it has work is
`deferred()` in the duty's definition, because the runner keeps every class it loads until it
ends, and `BackgroundDutiesTest` holds the list. See
[SCHEDULING.md "The background runner"](SCHEDULING.md#the-background-runner).

---

## Logging

The logger is decomposed along its seams under `App\Core\Logging`: `Logger` gates on
`LogThreshold`, stamps an immutable `LogRecord`, and dispatches to the sinks: `ConsoleSink` (sole
stdout owner), `FileLogSink` (per-script log + source-tagged `app.log`, size-cap rotation;
`LogArchive` owns the archive naming *and* the predicate that recognizes it, so pruning only
ever deletes files we created), `TaskLogCapture` (per-job/per-file task-log buffers, scope
tokens through `beginFileScope()`, with an idempotent, `finally`-safe `close()`). `LoggerFactory` resolves
the threshold (config, overridden by `--debug`/`--log-reasoning`/`--silent`) and assembles the
once-per-worker `Logger`; the constructor does no I/O.

A process's log file is boot-only, with exactly one sanctioned exception. `Config`
resolves `$scriptName`/`$logFile` once, in its constructor, because the sinks open against
them; `bin/run.php --run <task>` (task name from argv) and a scan's lane children (inherited
`TASK_ID`) therefore already write `<task>.log`. The task worker cannot: it is spawned before
a job is picked and then drains many jobs on one process. So the per-script sink is reached
through `ProcessLogRouter`, and `LoggerFactory::beginTaskLogScope($taskId)` redirects it to
`<task id>.log` for one job. It is a redirect rather than an added destination, so line volume is unchanged
and the task file is never opened twice in one process. `TaskWorkerService` closes the
`ProcessLogScope` in a `finally`; a redirection that outlived its job would misfile the next
one. Do not reach for this anywhere else, and never make `Config::$logFile` mutable instead.

- Inject `LoggerInterface` rather than `Logger`. The interface is the message API
  (`debug()` through `error()`, `echo()`, `logThrowable()`, `detail()`), and the control surface stays on
  the concrete `final Logger`, injected only at a composition point. In a test, mock
  `LoggerInterface`, or build a real Silent-threshold `Logger` with a `CollectingLogSink`, and
  never mock the final class.
- Logging never throws, and a broken sink degrades in place. `NoEchoForLoggingRule` forbids
  `echo` and `print` in `App\` outside its allowlisted output boundaries.
- `error_log()` is banned, and so is the rest of the diagnostic-output family.
  `error_log()` writes to whatever the SAPI decided its error log is, which is the server's
  own stream under FrankenPHP, stderr under `php -S`, and possibly nowhere under a CLI worker,
  so the line
  reaches neither `logs/` nor `minimum_log_level`, `--silent`, or the per-task log redirect.
  Pre-boot failures, before a Logger exists, use `bootError()`. `trigger_error()`/`user_error()`
  hand the message to whichever error handler happens to be installed (and `E_USER_ERROR` is not
  catchable); `var_dump()`, `debug_print_backtrace()` and output-mode `print_r()` and
  `var_export()` write into the response body. `print_r($x, true)` / `var_export($x, true)`
  *return* a string and are the normal way to render a value into a log message.
  Enforced: `NoDiagnosticOutputRule` (sole exemption: `Result`'s documented
  `getValue()`-on-a-failure `E_USER_WARNING` tripwire, which must fire regardless of threshold).
- `echo()` is the raw stdout channel, for command output and `--list`. It bypasses the
  threshold, including silent, goes only to `ConsoleSink`, and is never captured to a task log.
  Anything that has to appear in the stored task log is logged at `info` or above.
- Levels are the `LogLevel` enum, including `Notice` for an expected 4xx condition. A log
  timestamp follows `general.timezone` with an explicit numeric offset and is never forced to
  UTC, because a self-hosted log is read by the user, and the file logs and the UI log viewer
  share the convention.
- A message never starts with a `[Category]` prefix. The category is the logger's own
  argument, or `withCategory()` on a Result, and the sinks print it. Enforced:
  `NoBracketPrefixInLogMessageRule`.
- A category is the producing class's short name, or a channel several classes share. Derive
  the first with `LogCategory::forClass(self::class)`, and use `static::class` in a parent
  method that logs for its concrete subclass. A class identity constant holds `self::class` and
  goes through `LogCategory::forClass()` too, so no short name is typed by hand. A channel is a
  typed constant in `App\Core\Logging\LogChannel`, which owns its spelling. The logger stays one
  injected `LoggerInterface`, because it is a process singleton, so the category travels as an
  argument. The rule covers `Result::withCategory()`, the SQL runner's category, and the other
  forwarding APIs. Console presentation labels are typed constants in `App\Core\Logging\ConsoleLabel`.
  They use the same argument and are accepted at the same boundaries.
  Omitted, null, and forwarded categories keep their meaning. Enforced:
  `LogCategoryMustBeDeclaredRule`.
- Every line passes through `AddressRedactor` before any sink sees it, so a message may name
  an address or a path as it is. Public addresses, the user's own host names, and home folder
  names are masked. A line that has to keep a client address whole starts with one of the
  redactor's phrase constants, which only the failed sign-in lines do. See
  [SECURITY.md](./SECURITY.md#addresses-in-logs).
- Batch presentation, meaning the banners and the item counters, lives in `BatchLogPresenter`.
  `Logger` imports nothing from Tasks or MediaProcessing and exposes only the pending-preamble
  and line-prefix primitives the presenter drives. Banner visibility is per-run state a task
  sets in `beforeBatch()` rather than a constructor side effect. The presenter is a process
  singleton, so a `setShowItemPath(false)` in a constructor silences the per-file banner for
  every later run on that process, whatever task it belongs to.
  (Enforced: `BannerVisibilityOwnershipTest`.)
- A running job's records also go to its live file, `<runtime dir>/live/job-<id>.log`,
  through `LiveLogSink`, at `task_log_level`. The task log viewer follows that file rather
  than the shared `<task>.log`. While a viewer has Debug lines on, each poll touches
  `job-<id>.watch`, and every process of the job adds debug to the live file alone for ten
  seconds after the touch. `detail()` writes a line only that viewer receives, such as a
  tool's progress, so nothing durable fills with it. The job's owner removes the file through
  `TaskJobLifecycle::endLiveLog()` after its last line and its last saved-log flush, because
  the viewer reads the saved log the moment the file is gone.

---

## Secrets — `#[\SensitiveParameter]`

A parameter that carries a credential is marked `#[\SensitiveParameter]`. PHP then
replaces the value with `(Sensitive Parameter)` in exception traces,
`debug_backtrace()`, and `debug_print_backtrace()`. A URL or a command interpolated into a
log line or a Result failure goes through `UrlRedactor::redact()` or
`CommandRedactor::redact()`, which covers the log-line leak. The attribute closes the
other one, which is the stack dump `logThrowable()` or an uncaught exception writes.

Name the parameter after what it is: `$password`, `$apiKey`, `$jwt`, `$publisherKey`,
`$token` for a Plex/Jellyfin/API bearer, `$passwordHash`, `$plaintext`, and any
compound `*Token` (`$sessionToken`, `$refreshToken`, `$csrfToken`). A boolean named
after a secret (`$hasApiKey`, `$settingPassword`) is a flag, not a value, and is
not marked. A `$token` / `$instanceToken` / `$processToken` that is a lease, a path
segment, or a search-query atom is not a credential either, and those methods are
allowlisted on the rule.

Two shapes that are not a secret *name* still carry one, and are marked by hand:

- `HttpClient` request `$headers`, because every Servarr, Plex, and Jellyfin call puts the
  live key in that array (`X-Api-Key`, `X-Plex-Token`, `Authorization`), and this is the
  deepest frame of every outbound request. The rule special-cases that class.
- `$urlWithKey`, the only URL parameter that may contain `?apikey=`, which today is
  `ServarrCoverClient::httpFetch()` after `appendApiKeyToUrl()`. The name is the signal that
  this one URL is not like the others.

```php
public function login(string $username, #[\SensitiveParameter] string $password): Result
{
    // ...
}

final readonly class Connection
{
    public function __construct(
        public string $id,
        #[\SensitiveParameter] public string $apiKey,
    ) {}
}
```

Do not put a credential in a generic `$key` / `$hash` parameter: most `$key`s are
settings keys and most `$hash`es are content hashes, so the rule cannot see them.
Call it `$jwtKey` or `$passwordHash` so the name is the signal.

Enforced: `SensitiveParameterMustBeAttributedRule`, `LoggedUrlMustBeRedactedRule`,
`LoggedCommandMustBeRedactedRule`.

---

## Versioning

`App\Core\AppVersion` is the single authority for the app's version identity, which is the
SemVer core plus the release channel, such as `0.1.0-beta`, and the literal is never restated.
The DB schema version (`SchemaMigrator`) and the config schema version (`ConfigJsonStore`) are
independent machine gates. The standard, the release procedure, and where the version has to
appear, in backup filenames, the Status page, the API, and the CLI, are in
[`VERSIONING.md`](./VERSIONING.md). PHPStan folds `AppVersion` constant literals, because
`treatPhpDocTypesAsCertain: false` means `@var` cannot widen them, so build a version string
branch-free and never branch on `CHANNEL === ''`.

---

## Custom PHPStan rules index

All custom rules live in `tests/PHPStan/Rules/` (fixtures in `tests/PHPStan/data/`), are
registered in `phpstan.neon`, and each has a matching `*Test`. The full mechanics and
allowlists are documented on the rule classes. When adding a rule, document it in the relevant
section above and add a row here. This table is the completeness check, and it lists exactly
the classes in `tests/PHPStan/Rules/` (89 as of 2026-12; EntryPointScope and SourceTree are helpers, not
rules). Enforced: `PhpstanRuleInventoryTest`, which checks the class, the `phpstan.neon`
registration, the `*RuleTest`, this table and a mention in a section above against each
other in both directions, plus the count above.

| Rule | Enforces |
|---|---|
| `ResultMustBeHandledRule` | A `Result`-valued statement is returned, assigned, or `->log()`'d, never dropped |
| `ResultMarkHandledOutsideHandlerRule` | Only `ResultHandler` calls `Result::markHandled()`, so a result is logged rather than stamped |
| `ResultGetValueRequiresSuccessCheckRule` | No `getValue()` before an `isSuccess()` or `isFailure()` check on the same variable |
| `ResultNotUnwrappedInBooleanContextRule` | No `Result` used directly in `if`, `!`, `&&`, or a ternary, where an object is always truthy |
| `ResultNotCheckedAfterAssignRule` | An assigned `Result` is inspected, returned, passed on, or logged |
| `ResultFailureMustUseSubtypeHelperRule` | A failure uses `Result::databaseFailure()` and its siblings, not the generic `Result::failure()` |
| `ResultHappyPathBuriedRule` | The happy path is not buried inside `if ($result->isSuccess())` |
| `DeepNestingGuardClauseRule` | No chain of three or more sole-statement nested `if`s, which guard clauses replace |
| `NoThrowOutsideBootstrapRule` | `throw` only in the bootstrap, tripwire, and SQLite-wrapper allowlist and in exception classes |
| `NoCatchWithoutResultTranslationRule` | A `catch` logs, rethrows, or produces a `Result::*Failure()` |
| `SqlitePrepareErrorMustBeLoggedRule` | A `prepare() === false` branch logs, throws, or returns a failure |
| `NoRawFetchArrayInRepositoryRule` | No hand-rolled `fetchArray()` loop, because reads go through `SqliteStatementRunner` |
| `ErrorPayloadMustBeLoggedRule` | A client error response is preceded by a server-side log call |
| `RefusedInputMustLogAtNoticeRule` | Input a 4xx refuses is not logged as a warning or an error |
| `ReaderMessageMustBeUsedRule` | A reader sees a Result's message through `ReaderMessage::of()`, which keeps a raw database error in the log |
| `ShellArgumentMustUseCommandLineRule` | No `escapeshellarg()` or `escapeshellcmd()`, because a command is a `CommandLine` passed as argv |
| `NoBootstrapUsageOutsideEntrypointRule` | `Bootstrap` is referenced only at the composition root |
| `NoServiceLocatorInjectionRule` | No container (`DI\Container` or PSR-11) injection outside the allowlist |
| `NoNewOfInjectableClassRule` | No `new` on a class whose constructor takes a service, meaning an interface or a class holding mutable state |
| `NoMercureEnvAccessRule` | No `getenv('MERCURE_*')` outside `MercureSettingsFactory` |
| `MediaServerRequestMustStayOnOneTitleRule` | No media server request carries `force`, asks for an analysis, or names every Plex section, so a library scan is never a metadata refresh of a library, and no request sends Sonarr, Radarr, or Lidarr a refresh command or asks Jellyfin or Emby to replace metadata, refresh every library, or start a scheduled task |
| `NoMercureTopicLiteralRule` | Mercure topics come only from `MercureTopics` |
| `NoMercureInlinePayloadRule` | Mercure payloads come only from the typed event factories |
| `NoDirectMercureTransportAccessRule` | Only `MercurePublisher` injects `MercureTransport` |
| `V1ControllerMustUseV1ResponderRule` | A v1 controller answers only through `V1Responder` |
| `NoServarrEnvAccessRule` | No `getenv('RADARR_*'/'SONARR_*'/'SERVARR_*')` anywhere |
| `ConfigWriteMustBumpCacheRule` | A config write bumps its `VersionedCache` namespace |
| `NoInstanceConfigCacheRule` | No instance-level `$cached*` or `$*Cache` property in a service or repository |
| `MediaTableStateMustUseRegistryRule` | `media_table.*` setting literals appear only inside `MediaControlRegistry` |
| `ProcessOutcomeEffectInvariantsRule` | `ProcessOutcomeBuilder` sets effects only on an evaluated resolution, and never `changed` with `wouldChange` |
| `FileMutationMustUseInstallerRule` | `installNewVersion()` and `getNewVersionPath()` are called only inside `FileInstaller` |
| `FileExtensionMustBeReadThroughItsOwnerRule` | No `pathinfo()` read of an extension in `App\` or a view outside an allowlist, because a waiting or trashed name ends after the file's own extension and `FileExtension::of()` reads past the ending |
| `FileTransferMustBeUsedRule` | No `rename()` or `copy()` in `App\` outside an allowlist of non-media callers, because media bytes move through `FileTransfer` |
| `SubtitleTrackReadsGoThroughTheReaderRule` | No command line that extracts or streams a subtitle track out of a video outside `EmbeddedSubtitleReader` and an allowlist of remuxes, burns, and reads of other tracks |
| `FileCreationMustUseFileTransferRule` | No `file_put_contents()`, writing `fopen()`, `touch()`, `mkdir()`, `tempnam()`, `link()` or `symlink()` in `App\` outside an allowlist of callers that never create anything in a library, because what lands there takes its folder's permissions through `FileTransfer` |
| `IsWritableMustNotDecideRule` | No `is_writable()` in `App\` outside an allowlist that tries a no again by a write, because `DirectoryWriteProbe` answers by a write |
| `DatabaseTimestampMustUseDbClockRule` | No `gmdate()` in the database timestamp format `Y-m-d H:i:s` outside `DbClock`, which every datetime column is written through |
| `DateDisplayMustUseFormatterRule` | No `date()`, `gmdate()` or `strftime()` in `App\Web\Views` or `App\Web\Presenters`, which use `DateFormatter` |
| `AppPageHrefMustUseAppLinkRule` | A literal settings, Dashboard, or Staged Files href in Web markup goes through `AppLink` |
| `MediaQueryMustBindValuesRule` | No quote-doubling `str_replace` escape in `App\`, and a `build*Condition` method returns `SqlFragment` rather than `string` |
| `SqlInterpolationMustBeIdentifierOrFragmentRule` | Every hole in a statement's SQL is an identifier, an integer, or a fragment, never a value |
| `SinglePathNormalizerRule` | No reserved signature or inline copy of canonical path normalization outside `PathNormalizer` |
| `NoEchoForLoggingRule` | No `echo` or `print` in `App\` outside the allowlisted output boundaries, because messages go through `LoggerInterface` |
| `SettingReadMustUseRegistryDefaultRule` | No inline default restated for a registered settings key, because the registry owns defaults |
| `FetchOneMustNotIncludeLimitRule` | No `LIMIT` in SQL handed to `fetchOne()`, which appends its own and refuses a second |
| `BulkReadMustBeBoundedRule` | `fetchAll()` or `fetchColumnList()` over a library-sized table carries a bound (`LIMIT`, `=` or `IN` of a row-identifying column with a value or a bound list, a bare aggregate) or `/* bulk-read-allow */` |
| `SchemaStepReadMustBeBoundedRule` | A schema step, and a class in `App\Core\Database\Migration` a step calls, reads a whole result only when a `LIMIT` or a batch of IDs bounds it or the class is in the rule's `ALLOWED` with its reason |
| `MutatingTaskMustClaimRule` | A `mutatesFiles` task with its own `processItem()` calls `claimFileForMutation()` |
| `TaskResultMustCarryReportRule` | A user task's results carry a `FileReport`: no bare no-op, dry-run no-op, reportless outcome, or passed-up failure, and a failure's first line is fixed text |
| `TaskSkipReasonMustBeDeclaredRule` | A task's own reason for leaving a file as it was is a `TaskSkip` built from a constant carrying `#[SkipReason]` on the task, with every placeholder filled |
| `LoggedUrlMustBeRedactedRule` | A URL interpolated into a log line or a Result failure goes through `UrlRedactor::redact()` |
| `LoggedPathMustUseLogTextRule` | A path written into a log line or a Result message goes through `LogText::path()` |
| `LoggedCommandMustBeRedactedRule` | A shell command interpolated into a log line or a Result failure goes through `CommandRedactor::redact()` |
| `ConstantFoldedCatalogMustStayPureRule` | A class that memoizes itself into a `static …Memo` reads no request, config, clock, or filesystem |
| `SettingReadMustMatchItsStoreRule` | A registered key is read through the store it is declared against, `setting*()` or `fileSetting*()` |
| `SensitiveParameterMustBeAttributedRule` | A parameter named for a credential (password, API key, JWT, bearer token) carries `#[\SensitiveParameter]` |
| `NoBracketPrefixInLogMessageRule` | No `[Category]` prefix inside a log message, because the category is its own argument |
| `IdentityDeleteMustUsePurgerRule` | `MediaIdentityPurgeRepository`'s `deleteOrphaned*()` methods, and a raw `DELETE FROM` an identity table, are called only from `LibraryDataPurger`, apart from Split Apart's own delete in `TitleMergeRepository` |
| `MediaFilesBackboneMustNotGrowRule` | No `ALTER TABLE media_files ADD COLUMN` or `addColumnIfMissing('media_files', …)`, because new facts go in a side table |
| `MediaFilesVersionColumnsAreWriteOnceRule` | No `UPDATE media_files` that sets a path, name, size, mtime, edge hash, or creation time, because a changed file gets a new row, except a fill of a NULL edge hash |
| `TitleChangeWritersRule` | SQL that writes a title's folder, its merge, or a choice the Title History records appears only in the classes the rule lists, so each writer decides once who its change is from |
| `NoRequestStateOnLongLivedServiceRule` | No `Request`, superglobal, or per-run option value written onto an instance property, while holding the per-run options object is required |
| `NoDiagnosticOutputRule` | No `error_log()`, `trigger_error()`, `user_error()`, `var_dump()`, `debug_print_backtrace()`, or output-mode `print_r()` or `var_export()` |
| `LayerDependencyMustPointDownRule` | A name in `App\` points at its own layer or a lower one, apart from the vocabulary types and allowed edges on the rule |
| `ClassConstantMustDeclareTypeRule` | Every class, interface, trait, and enum constant declares its type |
| `ProcessEnvironmentWriteMustBeOwnedRule` | `putenv()` in `App\` only in the classes that own the process environment |
| `HostPlatformMustBeAskedRule` | No `PHP_OS_FAMILY`, `PHP_OS`, or `DIRECTORY_SEPARATOR` compared with a string in `src/` or `bin/` outside `HostPlatform`, which every platform branch asks |
| `ConnectionTypeMustNotBeSwitchedOnRule` | No connection type named in `App\` outside its adapter and the migration steps, apart from the files on the rule's allowlist |
| `ConnectionAdapterMustNotBeNamedRule` | No class of an adapter folder named in `App\` outside `App\Connections` and `App\Kernel`, apart from the files on the rule's allowlist |
| `MediaKindMustNotBeSpelledRule` | No media kind spelling compared, matched, listed in `in_array()` or compared with a kind column in SQL in `App\` outside `MediaKind`, the adapters, and the schema, apart from the methods on its `NOT_A_KIND` list |
| `ConstructorOnlyPropertyMustBeReadonlyRule` | A typed instance property written only in `__construct()` is `readonly` |
| `LogCategoryMustBeDeclaredRule` | Log categories derive from class identity or use the central channel catalog |
| `WallClockElapsedRule` | Wall-clock subtraction appears only in reasoned shared-timestamp and calendar cases |
| `TitleArtworkAddressMustUseAuthorityRule` | A title's image address is built only by `TitleArtworkUrls`, the builder it uses, and the artwork route |
| `JsonEncodeMustUseJsonRule` | Source JSON encoding uses `Json`, apart from reasoned adapter boundaries and an immutable migration |
| `JsonDecodeMustUseJsonRule` | Source JSON decoding uses `Json`, apart from named HTTP adapters and frozen migration steps |
| `RequestInputMustUseRequestJsonRule` | JSON read from a request is decoded only by `RequestJson`, under the limits of a request body, wherever the value is handed |
| `TaskKeyMustNotBeSpelledRule` | No issued task key in a string in `src/` or `bin/` outside its `#[Task]`, system `TaskDefinition`, or media server descriptor, apart from the migration steps and the schema |
| `TitleYearMustUseShownAuthorityRule` | No SQL in `src/` reads a title's year as `<alias>.release_year`, with the alias written out, interpolated, or joined on, outside `ShownTitleIdentity`, apart from the classes its `ALLOWED` list names with a reason, the migration steps, and the schema |
| `TitleReleaseDateMustUseShownAuthorityRule` | No SQL in `src/` reads a title's release date through `media_title_details` or its side alias, such as `mtd.release_date`, outside `ShownTitleIdentity`, apart from the classes its `ALLOWED` list names with a reason, the migration steps, and the schema |
| `ScanWorkStaysInsideItsPathsRule` | Scan code hands a media server, a media manager, a metadata provider, or the change feed only the scan's `ScanFence` or the `ScanPaths` it selected, never plain paths, and only scan code builds a fence over selected paths |
| `FileFormatListMustUseCatalogRule` | No hand-written list in `src/` of the file types a feature takes outside `VideoContainers` and `SubtitleFormat`, apart from task defaults and the classes on its list |
| `EpisodeCodeMustUseAuthorityRule` | No episode code built by hand in `src/` outside `EpisodeCode`, apart from `EpisodeParser`'s own lines |
| `DurationTextMustUseFormatterRule` | No clock pattern or unit after time arithmetic in `src/` outside `DurationFormatter`, apart from the file formats on its list |
| `CountNounMustUseFormatterRule` | No ternary in `src/` chooses a noun's singular or plural by a count of 1 outside `CountFormatter` |
| `PluralInParenthesesMustUseFormatterRule` | No string in `src/` writes a noun's plural in parentheses, such as "file(s)", outside a regular expression's group |
| `ConnectionInUseMustUseAuthorityRule` | No SQL in `App\` spells whether a connection is in use or can be asked outside `ConnectionInUseSql`, apart from the migration steps |
| `ConnectionNeedMustUseAuthorityRule` | No string in `App\` or in a view template says by hand what connection a piece of work needs outside `ConnectionNeed` |
| `ScriptTaskApiOnlyRule` | A file in a listed folder, starting with `examples/script-tasks`, names only PHP built-ins, classes marked `#[ScriptTaskApi]`, and classes in its own folder |
