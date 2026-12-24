---
covers:
  - src/Config/SettingsRegistry.php
  - src/Config/Config.php
  - src/Config/AppSettingsRepository.php
  - src/Config/SettingsStoreReader.php
  - src/Config/Loading/ConfigSettingsHydrator.php
  - src/Config/Writing/ConfigJsonStore.php
  - src/Config/.config.json.template
  - src/Config/Automatic/AutomaticSettings.php
  - src/Web/Config/WebSettingsReader.php
  - src/Web/Controllers/SettingsSaveController.php
  - src/Web/Controllers/SettingsBackupController.php
  - src/Backup/SettingsBundle
  - src/MediaTable/Presets/PresetSelectionSettings.php
  - src/Web/Views/partials/settings-bundle-modals.php
  - web/assets/js/app/settings-bundle.js
  - tests/PHPStan/Rules/SettingReadMustUseRegistryDefaultRule.php
  - tests/PHPStan/Rules/SettingReadMustMatchItsStoreRule.php
---

# Settings

Every setting key is declared once in `App\Config\SettingsRegistry`, owned by exactly one
store, read without restating its default, and written through that store's one writer. The
writer bumps a cache namespace, so a save in one FrankenPHP worker reaches every other worker
on its next request.

This document covers the registry, the two stores, how a value is read and written, how a
change reaches every worker, and the settings bundle that carries configuration between
installations. The pages that edit settings are [SETTINGS_UI.md](SETTINGS_UI.md).
The binding rules are CODING_STANDARDS
["Settings storage — one owner per key"](CODING_STANDARDS.md#settings-storage--one-owner-per-key).

## Contents

- [The registry](#the-registry)
- [The two stores](#the-two-stores)
- [Reading a setting](#reading-a-setting)
- [Writing a setting](#writing-a-setting)
- [Propagation to every worker](#propagation-to-every-worker)
- [Page saves and single-key saves](#page-saves-and-single-key-saves)
- [A library path that names no folder](#a-library-path-that-names-no-folder)
- [A new setting](#a-new-setting)
- [The settings bundle](#the-settings-bundle)
- [The guards](#the-guards)

## The registry

`SettingsRegistry` is the go-to file for every configurable default in the app. It holds two
kinds of entry.

| Entry | Shape | Changed by |
|---|---|---|
| A setting | A row of `SettingsRegistry::definitions()`, keyed by the setting key | A user, on its settings page, or the app itself for an internal row |
| An app default | A typed `public const` on the class, such as a timeout, a page size, or a curated map | A developer, by editing the file |

A row carries these fields.

| Field | Meaning |
|---|---|
| `type` | `string`, `int`, `bool`, or `json`. `AppSettingsRepository` casts a stored value by it on read. |
| `category` | The `app_settings` row's category, and the group the Developer page lists the key under. |
| `default` | The default as a string. A bool default is `'1'` or `'0'`. |
| `store` | `STORE_FILE` for config.json's `global_config`, or `STORE_DB` for the `app_settings` table. |
| `min`, `max` | The bounds of an `int` key. Every save route checks them through `intBoundError()`. |
| `auto` | The key accepts `SettingsRegistry::AUTO` in place of a value. |
| `advanced` | The settings pages hide the key until Show Advanced is on. It changes nothing else. |
| `internal` | A key with no settings editor: app-written state, such as `config_sync.*` and `media_table.last_*`, or `security_claim_code`, which is decided before the first start and stored by provisioning. |

The static helpers answer every question about a key, and each one reads the row.

| Helper | Answer |
|---|---|
| `storeFor()`, `fileBackedKeys()` | The owning store. An unknown key is `db`. |
| `typeFor()`, `categoryFor()` | The type and category, with `string` and `general` for an unknown key. |
| `defaultFor()`, `defaultInt()`, `defaultBool()` | The default. They throw `\LogicException` for an unknown key, which is a typo rather than a runtime state. |
| `intBounds()`, `intBoundError()` | The bounds, and the message a save shows for a value outside them. |
| `isAdvanced()`, `advancedKeys()` | The Show Advanced curation. |
| `isAutoValue()` | Whether a stored value is the Automatic sentinel for a key that accepts it. |

Every reader takes the rows from `SettingsRegistry::definitions()`, which declares each row's
type, `SettingDefinition`, so PHPStan checks every field a reader uses. The rows live in three
private constants of fewer than 256 rows each, joined by `definitions()`, because PHPStan infers
a constant array's shape row by row only up to 256 rows and reads a longer one as a loose array
of scalars, in which a misused field passes unnoticed. Each constant is returned through a method
that declares the row type, which PHPStan then checks row by row, and `SettingsRegistryRowTypeTest`
fails when one of them grows past 256 rows. A new row goes in the constant whose section it
belongs to, and a section that would pass the limit is split in two.

`defaultInt()` also throws for an auto-capable key, because `(int) 'auto'` is 0 and 0 is a
plausible worker count. `AutomaticSettings` resolves those keys instead. The six auto-capable
keys are `general.timezone`, `mediainfo_workers`, `library_cache_size_mb`,
`scan.parallel_enrichment_processes`, `tasks.max_parallel_workers`, and `library.long_names`. CODING_STANDARDS
["\"Automatic\" settings — the app sizes it for this machine"](CODING_STANDARDS.md#automatic-settings--the-app-sizes-it-for-this-machine)
holds their rules.

Three kinds of default stay out of the registry. A task option default lives on the task's
`#[Task]` attribute, because the precedence chain of
["Task options — three tiers, one owner"](CODING_STANDARDS.md#task-options--three-tiers-one-owner)
owns it, and a registry default there would override the user's saved setting. An
`App\MediaProcessing` value-object default stays with its value object, because that layer
imports nothing above it. A true invariant, such as a protocol fact, is code rather than a
default.

## The two stores

Each key has one writable store, and no read consults both.

| | config.json `global_config` | `app_settings` table |
|---|---|---|
| Owns | Deployment-shaped keys: directories, log levels, `server.*`, `security_*`, `tools.*_path`, `development_mode`, `skip_hidden`, `mediainfo_workers`, `library_cache_size_mb`, `scan.parallel_enrichment_processes`, `tasks.max_parallel_workers` | User preferences and app-written state: `general.*`, `ui.*`, `tasks.*` except `tasks.max_parallel_workers`, `backups.*`, `media_table.last_*`, `config_sync.*` |
| Writer | `ConfigJsonStore::mutate()` | `AppSettingsRepository` |
| Cache namespace | `CacheNamespace::CONFIG_GLOBAL` | `CacheNamespace::APP_SETTINGS` |
| Read API | `Config::fileSettingString()`, `fileSettingInt()`, `fileSettingBool()` | `Config::settingString()`, `settingInt()`, `settingBool()` |
| Restored by a database backup | No | Yes |

A setting read before the database opens is a file key. `library_cache_size_mb` is one,
because `MainDatabase` applies it while opening the library database, before `app_settings`
can be hydrated from it. An Automatic int key is a file key too, because `app_settings` casts
an int on read and the word `auto` would arrive as 0. That is why
`tasks.max_parallel_workers` lives in config.json while the other `tasks.*` keys live in
`app_settings`.

`SettingsRegistry::HAND_EDITED_KEYS` lists the keys only a person editing config.json changes:
`script_tasks_enabled`, `development_mode`, `skip_update_backup`, `development.tmdb_base_url`,
`updates.feed_url`, and `tools.trusted_folders`.
`ConfigJsonStore::mutate()` keeps
each as the file has it, whatever an edit asks, and a whole-document rollback keeps it too. No
settings page, bundle, or restore names one, and `ScriptTaskMasterSwitchTest` holds that.

A database restore brings back preferences and leaves the infrastructure with the
deployment's config.json. That split is deliberate. A restored database never resurrects
another machine's directories or Mercure keys.

`data_dir`, `log_dir`, `db_dir`, and `main_log_filename` are boot-only. They have no registry
row and no editor, the log sinks and database handles are open against them, and a change
takes a restart.

Ownership has two arms. `SettingsStoreReader::isFileBacked()` treats a key as file-backed
when the registry says so, or when the live config.json document already carries it.
`fileBackedKeyLookup()` returns both sets, and the settings bundle rejects every key in it.

## Reading a setting

A reader never names a default. The read API takes the fallback from the registry, so the
reader and the catalog cannot drift apart.

| What is read | API |
|---|---|
| A registered `db` key | `Config::settingString()`, `settingInt()` or `settingBool()`, from the hydrated overlay |
| A registered `file` key | `Config::fileSettingString()`, `fileSettingInt()` or `fileSettingBool()`, from the current document |
| A web scalar preference | `App\Web\Config\WebSettingsReader`, which keeps the string, bool, and int normalization the pages expect |
| A value fresher than request-start hydration | `AppSettingsRepository::getByKey()`, falling back to `SettingsRegistry::default*()` |
| An unregistered operational key | `Config::getStringSetting()`, `getIntSetting()` or `getBoolSetting()` with an explicit default |
| A value shown in a form | `SettingsStoreReader::loadForPage()` |

The two registered APIs are not interchangeable. `settingBool()` on a file key reads the
`app_settings` overlay, finds nothing, and returns the registry default whatever config.json
says. A missing key and a key at its default look the same from the caller's side, so the
mistake shows only when someone changes the value. `fileSetting*()` throws for a `db` key, so
the mistake cannot be made the other way either.

A form reads the raw configured value rather than a `Config` getter. Several getters apply a
fallback, such as `getDbBackupDir()` resolving to `{data_dir}/backups`. A form that showed the
resolved value would save it back as an explicit choice, and an empty field, which means the
default applies, would stop being possible.

`LogClock` reads `general.timezone` with an empty-string sentinel rather than through the
registry. An unset zone means the host's own zone for log timestamps, while the display
formatter resolves the same key through Automatic.

### The web server's size

An environment variable wins over a setting in one place. `TABULARR_WEB_WORKERS` and
`TABULARR_PHP_THREADS` win over `server.worker_count` and `server.php_threads`, so a container or
a service can be sized where it is defined. `App\Config\Deployment\WebServerSize` is the one
resolver, which the Caddyfile render, the idle memory release, and the General page ask. A
variable it cannot use is ignored with a note in the render's output and on the page, and a
stored number is held to its bounds, so no size keeps the server from starting. The page draws
a decided field read only, and it posts nothing.

## Writing a setting

`SettingsSaveController::persistSettingToItsStore()` routes each value to its one store, and
never to both.

`ConfigJsonStore::mutate()` is the only writer of config.json.

- It holds an exclusive lock on `config.json.lock` across the whole read, edit, and write. Two
  writers that only took turns on the write would each write a document read before the
  other's change landed, and the later one would put back a version missing the earlier edit.
- It applies the schema housekeeping and validates the document through `ConfigNormalizer`
  before anything touches the live file.
- It writes a temporary file beside config.json and renames it over the live one, keeping the
  live file's mode. A reader sees the old document or the new one and never half of one.
- It ends the file with `"\n"` rather than `PHP_EOL`, so a save on Windows does not churn the
  line endings of a file a Linux deployment reads.
- It bumps `CONFIG_GLOBAL` after the write. The bump is logged and never fails a write that
  already succeeded.

`AppSettingsRepository::upsertRaw()` writes one `app_settings` row and bumps `APP_SETTINGS`.
It skips a write whose value is already stored, because every bump makes every worker reload
every setting, and several callers save state without diffing it. `upsertTogether()` writes
settings that only mean something together in one statement, and `getByKeys()` reads them in one.

## Propagation to every worker

`ConfigSettingsHydrator::hydrate()` runs on every web request in `WebKernel` and once at CLI
boot in `Bootstrap`. It costs a version check when nothing changed.

1. `VersionedCache` returns the config.json document for `CONFIG_GLOBAL`, reloading it only
   when the namespace version moved. `Config::refreshFromDocument()` re-applies the runtime
   values and the client mount map.
2. `VersionedCache` returns every `app_settings` row for `APP_SETTINGS`, and
   `Config::setDatabaseSettings()` replaces the overlay.
3. `RunOptions::applyMasterDefaults()` pushes the `tasks.default_*` master defaults, which are
   tier 2 of the task-option precedence chain.

A failed config.json load returns an empty document, and the hydrator then keeps the values
`Config` already holds. A transient read error never resets a live worker to its defaults.

`refreshFromDocument()` leaves the boot-only values alone. Every other `global_config` value,
the security policy included, reaches a long-lived worker on its next request after the app
writes config.json. A hand edit moves no cache version by itself, so a long-lived worker reads it
at the app's next write of config.json or at a restart, and a new process, such as the one
`bin/run.php` starts for a task, reads it when it starts. A hand edit of the libraries or the
connections changes nothing at all, because the database is their one store, see
[DATA_DIRECTORY.md](DATA_DIRECTORY.md#the-copy-of-the-libraries-and-the-connections). With none of these,
`security_authentication_method` still read its old value 300 s after a hand edit on a `.deb`
install, and `script_tasks_enabled` 125 s after one, on 2026-11-06.

`CliTaskRunner` and `TaskWorkerService` hydrate again before each run, so a long-lived CLI
process does not carry a stale overlay into work it starts. The background runner hydrates on
each pass of `SchedulingDuty`.

## Page saves and single-key saves

Every settings page with a scalar form posts to its own route, and each route calls
`SettingsSaveController::saveScalarPage()` with the page's `SettingsPage` case. No page has a
second copy of the loop. The handler runs these steps in order.

1. It keeps only the keys the request carries. A key that is present and empty is kept,
   because that is a user clearing a field.
2. It refuses a directory key from `SettingsRegistry::DIRECTORY_SETTING_KEYS` that names a
   folder which does not exist. A configured directory that is missing stops every task at
   boot, so the refusal comes while the user is still looking at the field.
3. It runs the page's own check from `pageValidationProblem()`. File Naming checks the version
   tag, and Scanning checks the exclusion globs, the `@group` references, and that Detailed
   MediaInfo holds a recognized option. Tasks checks that
   results are not kept longer than the task records they belong to, and that each of its
   choice fields holds a recognized option. General checks that Tabularr Address is blank or an
   http or https address with a host and no credentials, query, or fragment. Backups refuses a
   `library_list_dir` inside a library, where a scan would list the exports. A new `temp_dir`,
   `trash_dir`, or `transcode_dir` that is a library's own folder or holds one is refused through
   `AppFolderPlaces::refusal()`, as a settings file's is. Tasks also checks that `custom`
   placement has a `temp_dir`, because that placement has no folder to fall back to. Media Tools
   asks `ToolLocator::refusal()` about each tool path the save changes, and Metadata checks that
   the Address for Plex of the Tabularr Metadata Provider is a usable address.
4. Per key, it checks the int bounds and a log level's name, then persists the value. A new
   log threshold applies to the running logger at once.
5. It records a `SettingsChanged` event naming how many values differ from the pre-save
   snapshot. A save that changed nothing records nothing.
6. It hands the changed keys to the page's `applySavedChanges()`. Scanning marks the stored
   library statistics stale when an enrichment rule changed, and starts no run.
7. It answers with the status line and the page's `saveSuffixHtml()`, such as the theme
   switch out of band.

The page form carries `data-settings-form-post="changed"`, and `app/settings-form` drops
every setting whose value equals the last saved one, unless a Reset loaded it. A tab left open
therefore never writes its stale values over a change made in another tab.

`POST /settings/save` saves one key. It accepts a registered `app_settings` key that is not
`internal`, takes the type and category from the registry rather than from the request, and
applies the same bounds and retention-order checks a page save does. It refuses every `store=file`
key, because each one is saved by the page that validates it or by no page at all. The controls
with no page form behind them use it: the Show Advanced switch, the Schedules page's startup toggle, and in-app
preferences such as the table options, the filter options, and the top search scope.
Movie Matching and Series Matching save here too, and their answer raises
`provider-matches-changed`, so the top bar's Matches count follows at once. The save also publishes
`provider.matches.changed`, so the count follows in every other open tab.

Three saves sit outside these two routes.

| Save | Route | Why |
|---|---|---|
| Security | `SecurityController::save()` | The authentication, access, and session fields are validated as one unit, because a partial save is how an owner locks themselves out. |
| Metadata | `POST /settings/metadata/save` | The page's Save. It writes the page's scalar settings through `storeScalarPage()`, then the orders: `precedence`, the main order joined by commas, which is `metadata.source_precedence`, and `field_order[<field>]`, one field's order in `metadata.field_precedence`, where a `-` comes before the sources the field does not use and an empty value makes the field follow the main order again. An order equal to the main one is dropped rather than stored, and a field with no source above `-` is refused before anything is written. The form posts an order only when it changed, and the save compares the stored orders before and after, so it queues Rebuild Title Metadata once, and only when an order or `metadata.use_original_title` changed. `plex_provider.host` must be empty or an `http` or `https` address with no path. |
| Client path translation | `POST /settings/path-translation/save` | The client mount map is `path_mappings` in config.json rather than a registry key. |

Setup's Connections step saves its Metadata section through `POST /setup/connections/save`:
Provider Language, Series Matching, Movie Matching, and Read NFO Files, each checked against
its choices before any of them is written. Series Matching and Movie Matching are the settings
`metadata.required_series_providers` and `metadata.required_movie_providers`, which Settings →
Metadata also shows. Their keys keep the word providers, because no person reads them. Read NFO Files is `library.new_paths_read_nfo`, which the
New Library Paths section of Settings → Scanning also shows, by the same name and the same
description from `NewPathNfoChoice`, and saves with that page's Save. It is the NFO reading that a new library path starts
with: Setup's Libraries step gives it to each path it adds, and the path dialog's Add Path
starts with it. Once a path is added, its own `read_nfo` in config.json decides, and the path's
row on Settings → Libraries shows that, so a change to `library.new_paths_read_nfo` leaves every
existing path as it is.

The section's choices for every connection, Scan Requests and each permission, post to
`POST /setup/connections/every-connection` only the choices the person changed on the step, so
a connection edited in another tab since the step opened keeps that edit unless the same choice
is changed here too. The Metadata section's form names Provider Language, Series Matching, Movie
Matching, and Read NFO Files in `data-setup-changed-only`, so they post only when changed and a save
without a language keeps the stored one, while its provider switches post always, because a first
run adds the providers they propose. Under Scan Requests, the checked choice shows the folder watching warning
that a connection's own dialog gives, once for each media server that would miss changes.

Setup's Features step saves through `POST /setup/features/save` the settings of each feature
that some people want and others do not, which `App\Web\Config\Feature` lists: New Subtitles
with `new_subtitles.enabled`, `new_subtitles.languages`, `new_subtitles.list_no_language`, and
`speech_sync.new_subtitles`, Title Matching with `metadata.match_titles`, Wrong Match
in Media Server with `episode_guard.another_episode` and `episode_guard.not_matched`, and Online
Presets with `ui.online_presets`, which is off until a person turns it on because it is the one
setting that lets Tabularr ask presets.tabularr.com for anything by itself. List Embedded
Subtitles, `new_subtitles.list_embedded`, is left out of the step because its
`FeatureSetting::$inSetup` is false, so it is shown and saved only on the Scanning page, and a save
of the step leaves its value as it is. What a task does
with a finished output by default, `tasks.default_finished_output`, is no feature either. It stands in Safety on the General page, and
in Setup's Safety step, which posts it through the General page's save, because it decides whether a new version takes the place
of a person's file unseen. A feature's first setting is its switch and the settings after it
dim while it is off, except that `Feature::switches()` gives both guard settings, which each turn
one kind of wrong episode on and off, so the feature has no other setting and neither switch dims
the other. Specials Shown as Another Episode, `episode_guard.specials`, sits beside them on the
Metadata page but is no setting of the feature, because it changes which files the guard judges
rather than turning a kind on or off, so Setup leaves it out. The
step and the feature's Settings page show the same setting by the same name, and the label,
the description, and the control come from the feature's `FeatureSetting`, so both say the
same thing. The Settings view keeps its `<strong>` label literal, because the settings search
reads it from the source, and `FeatureSettingsAgreeTest` holds it equal to the feature's label.
A switch that posts nothing is off, as an unchecked box posts nothing, and a languages field
that posts nothing keeps its stored value. A setting with `FeatureControl::Choice`, such as
Check New Subtitles Against the Audio, draws a menu of its `choices`, and a save keeps the stored
value when the post names no choice it has. Its `warning`, when it has one, shows under the row
as a warning callout on the step and on the Settings page alike. The save reads each name through
`Request::getInputParam()`, because PHP turns each dot of a multipart field name into an
underscore. `TopbarCounts::alerts()` asks `FeatureSwitches` and drops the alert page of a feature
that is off from `AppDestination::alertPages()`, so the top bar and its More Pages menu show no link
to it and its count is never read. Metadata Matches is the one exception, because its areas of
Episode Matching and Media Server Matching need a person whether Match Titles by Name is on or off, and so
do the titles that lack a match their kind needs: while matching is off, it stays whenever any of
its areas has something waiting. Its count is always what waits in the area its overview
suggests, and its link always opens the overview. A
save that changes a feature's switch, through `/settings/save`, a page save such as Scanning's,
or the step's own save, calls `TopbarPagesNotifier`, which tells every open page's top bar
through Mercure, and its answer names the `topbar-pages-changed` body event in `HX-Trigger`, so
the tab that saved refreshes its bar even while the Mercure hub is away.
The guard and Online Presets have no page of their own, so `Feature::page()` is null for them.
A change of Online Presets leaves the top bar alone, but the guard's two switches decide what
Media Server Matching holds, which the top bar counts for Metadata Matches while the overview suggests
it, so `Feature::shapingTheTopBar()` lists the guard with the features that have a page, and
`TopbarPagesNotifier::isTopbarSwitch()` and the step's save treat each of its switches as one that
refreshes the bar. The step compares each switch rather than each feature, because one guard switch
changes the count even while the other keeps the guard on. Metadata Matches' own view switch follows
the same `topbar-pages-changed` event, so its tab counts change with the bar. The Summary page has a line for each
feature, which names the one guard switch that is on when the other is off, as in "Another
Episode only".

## A library path that names no folder

A library path that is blank, or that is `/` in any spelling, such as ` /` or `/media/..`,
names no folder. `PathNormalizer::namesNoFolder()` decides it.

- A load refuses that path alone, with the sentence a save has. The app starts, and the library's
  other paths and the other libraries work. The entry stands in `Library::$refusedPaths`, and no
  reader takes it for a path. Status names the library.
- Nothing is deleted or marked gone because of it. No import removes a stored path of that library,
  because the refused one may stand for any of them. A scan skips a folder no configured path holds
  and says so, as it does for storage that is away. A library-wide scan marks no row missing that
  no configured path holds, and Prune History and Logs keeps the rows of NFO files.
- A save in the app, and a settings file, that brings one is refused whole. A save that leaves out
  one the database already holds keeps it, until every path the database holds of that library is
  submitted.
- A backup that holds one is restored with it, and the report says so, because the restored database
  holds that library's files.

## A new setting

1. Add the row to the part list of `SettingsRegistry` that holds its section, with its type, category, default, store, and any bounds.
2. A file key also goes into the `global_config` of `src/Config/.config.json.template`, which
   is the shape of a fresh install. A `db` key never does.
3. Read it through the API for its store.
4. Add it to its page's `SettingsPage::keys()` and render its row, as
   [SETTINGS_UI.md](SETTINGS_UI.md#row-recipes) describes.
5. Run `SettingsKeyOwnershipTest`, which fails both on a key the app reads with no row and on a
   row nothing reads.

A file key that means the same thing on any machine may join
`ConfigBundleSection::PORTABLE_GLOBAL_KEYS`. Nothing joins it by default.

A setting that turns a feature on or off, or chooses what it does, also joins its case of
`App\Web\Config\Feature` as a `FeatureSetting`, so Setup's Features step shows it, unless its
`inSetup` is false, which keeps it on its Settings page only. It is a `db`
key, its Settings row takes its description from the feature, and a new feature names its
Settings page and the section there, and its alert page when it has one.

## The settings bundle

A settings bundle is a JSON file that carries a user's configuration to another installation.
`App\Backup\SettingsBundle\SettingsBundleService` owns the format, and the JSON API and the
Backups page both call it, so the format has one definition.

| Route | Use |
|---|---|
| `GET /ui/settings/export` | The bundle, scoped by `groups`. The Export Settings dialog previews this body and downloads the same one. |
| `POST /ui/settings/export` | The sealed file for moving to a new installation, scoped by `groups` and `sealed`, encrypted with `password`. See [Sealed files](#sealed-files). |
| `POST /ui/settings/import` | Imports a bundle from a JSON API client. |
| `POST /ui/settings/import/contents` | Opens a sealed `bundle_json` with `bundle_password` and answers each part's count for the import picker. |
| `POST /partials/settings/import` | Imports a pasted or loaded bundle from the Import Settings dialog, and answers with the import report. |

The format version is `SettingsBundleService::BUNDLE_VERSION`. An import reads every older
version and refuses a newer one with a message to upgrade first, because an older reader would
drop groups it does not know.

A file reaches the stores without the page that checks a value, so the import checks it.

- A setting's value must fit its type and bounds through `SettingsRegistry::acceptsStoredValue()`.
  One that does not keeps this installation's value and is counted in the report.
  `Config::settingInt()` also holds a stored number inside its bounds on every read, because a
  restored database and a hand edit carry one that nothing checked.
- A connection keeps its stored key and its switch only while its address, port, SSL, and base path
  stay as they are, which `ConnectionTarget` compares as the connections page does. A row that moves
  it arrives with no key and switched off, and the report names it. A row that gives it another type is
  skipped and named.
- A subtitle manager's `follows`, the Sonarr and the Radarr it follows, arrives through
  `Connection::followsFrom()`, which reads it as the connection dialog saves it, so a kind the file
  leaves out follows what the subtitle manager's own settings name.
- A Web URL with a scheme other than http or https is dropped by `ConfigNormalizer`.
- A title tag's color must be one the picker offers, because it becomes CSS.
- A trigger's uid is taken only in the shape `TriggerUid` writes, and only while no trigger here
  holds it.
- A section that is not the list an export writes is not read, and the dialog reads the API's
  `data` envelope as the server does, so the dialog counts everything an import applies. A file it
  can show nothing of disables Import, because a post that names no group applies every group.

### Groups

| Group | Source | In an export by default |
|---|---|---|
| `settings` | `app_settings`, less config.json-owned keys, run state, and the `paths` keys | Yes |
| `paths` | `path_nav_favorites` and `path_nav_recent_paths`, decoded into `favorites` and `recent` lists | Yes |
| `task_presets` | `task_presets` | Yes |
| `schedules` | `schedules` and their preset links | Yes |
| `triggers` | `triggers` | Yes |
| `notifications` | `notification_targets` and their events, through `NotificationTargetBundleSection` | Yes |
| `ui_presets` | The user's column, filter, style, rename, and track title format presets | Yes |
| `tags` | The title-tag configuration, through `TitleTagConfigurationTransfer` | No |
| `config` | Libraries, connections, the client mount map, and the portable `global_config` keys, through `ConfigBundleSection` | No |

`SettingsBundleService::GROUP_LABELS` names each group on screen, in the export picker, the
import picker, and the import report. `SettingsRegistry::SETTINGS_BUNDLE_DEFAULT_GROUPS` decides
which groups an export includes when the caller names none. `tags` is off because its import
adds and never updates. `config` is off because it rewrites the file that decides which
services the installation talks to and which folders it indexes.

A notification target travels by name, and its event conditions name libraries by config key, as
[What a file names](#what-a-file-names) says. A task or library the receiving
installation lacks is dropped from the condition, and an event whose whole list was dropped is
left out. The report names each library and each event, so an import never widens what a target receives. A chat or
push target's message choices travel in its settings from format 10 on. The import reads them
as a save does, and choices it refuses leave the target on its default messages, named in the
report. An older bundle carries none, so an existing target keeps its stored choices for the
events it receives, and the report says so. A Webhook or Script target never stores choices.

A trigger travels by name with its `uid`, because the uid is part of the webhook URL another app
holds. The import upserts on the name. A trigger this installation has by name keeps its own
uid. A new one takes the file's uid when no trigger here holds it, through
`TriggerRepository::create()`'s `$uid`, and a new uid otherwise. Each trigger whose URL differs
from the file's lands in the summary's `trigger_urls` with `old_path` and `new_path`, Import
Complete lists it under Trigger URLs to Change with both URLs, and the trigger keeps the old path
in `retired_hook_path`, so Settings, Triggers asks for the new URL until Copy URL copies it. A row
from a file written before uids carries the `id` its URL held, which gives the old path, and a
row with neither reports a new trigger with an empty `old_path`.

A trigger Setup made carries its `connection`, the connection's ID, which Setup finds it by. The
import gives it to the trigger while that has none and no other trigger here holds it.

A file written before the tasks were renamed holds triggers that the trigger wizard named after
the old name of their task, such as "Sonarr: Sync Subtitle Files 2". The import renames a trigger
whose name is exactly its source's name, a colon, and the old name of its own task, numbered from
2 or not, under the task's name now, as schema steps 254, 271, 274, and 302 renamed the stored
ones, so it matches the trigger here that the step renamed. `Trigger::sourceLabel()` gives the
source's name. Any other name is one a person wrote, and the import keeps it. The import also drops
the options of Shorten Long Paths for Windows that counted words from each preset and schedule of
the file, as step 302 dropped the stored ones, so each takes the defaults of the options that count
characters.

A UI preset travels with its `uid`, which `/api/v1/filter-presets/{uid}` and a search's
`filterPreset` name it by. The import upserts presets on their type and name. A preset this
installation has by name keeps its own uid, and a new one takes the file's while no preset here
holds it, through `UiPresetRepository::adoptUid()`. Any other new preset gets a uid of its own from
the `ui_presets_uid_given` trigger. A preset here whose stored settings the file changed lands in
the summary's `replaced_presets`, such as `Column preset "Mine"`, and Import Complete lists each one
under Presets Replaced, because a person who imports another person's file may not expect it. The
import compares what was stored before with what it stored, and reads a style preset before as
`StylePresetCheck::forImport()` would store it, because a default the import fills in, such as
`fillSoft`, changes nothing a person sees. A file a person exported from this installation
therefore names no preset. A
column preset of the file with no list of columns is left out rather than written over the one here.
A UI preset carries its `description` when it has one. A row without the key keeps the description
here, and a description longer than `PresetLimits::DESCRIPTION_LENGTH` is cut to it with a note.

A task preset matches on its `uid` first and then on its task and name, in
`TaskPresetRepository::importPresets()`, and one matched on its `uid` keeps its own name. Each one
whose options or description the file changed lands in `replaced_presets` too, by its name here
and its task, such as `Task preset "Nightly" of Library Scan`, and with `, which the file calls
"..."` after it when the file names it otherwise, because a person knows the preset by its name
here. One the file holds an exact copy of is not named, whatever the file calls it.

A file written before Add Locking Tags became Add Release Group Tags and Add Streaming Service
Tags holds rows of that task with options only it had, such as `streaming_platforms` and the
switches `add_release_group_tags` and `add_platform_tags`. The import splits its task presets,
schedules, and triggers the way schema step 254 split the stored rows, through
`V254TaskCatalogNames::splitFilePresets()` and `splitFileRows()`, so no list of streaming services
is lost, and each preset, schedule, and trigger that changes gets a line in Import Complete. A
twin trigger is new and has no URL in the file, so it is not listed under Trigger URLs to
Change, and its line says to add its URL to the program that called the first. A preset whose
`add_release_group_tags` was off only removed duplicate tags, so each schedule and trigger of Add
Release Group Tags that uses it first, here or from the file, and each row whose own options
switched it off, is turned off with `off_reason`, as SCHEDULING.md "Turned off by Tabularr" says.
A file written after the split holds none of those options, so its rows pass unchanged.

Favorites and recent paths are the `paths` group from format 11 on, listed in
`SettingsBundleService::PATH_KEYS`, and the `settings` group leaves both keys to it. A file
older than format 11 carries them as `settings` rows, which the import moves into `paths`
before it reads the scope, so checking or unchecking Favorites & Recent Paths decides them for an
old file too. An import replaces each list it carries.

A schedule carries `run_days` and `start_date` from format 18 on, so a weekly or monthly
schedule and the days of one every few days travel with it. A file older than format 18 holds
the seeded system schedules at the cadences they had then, and the import gives each one the
current seed through `ScheduleSeeder::currentSeedFor()`, as schema step 250 does for an
installation's own rows. A days schedule with no start date in the file keeps this
installation's start date, or counts from the day of the import.

A file older than format 19 comes from before seven tasks turned their extra work off by default,
and its presets, schedules, and triggers of those tasks did that work wherever they left the option
out. The import reads them as schema step V326 rewrote the stored rows: each such option a task
preset leaves out arrives on, through `V326TaskDefaultsMatchTheirNames::options()`, and a schedule
or trigger of such a task with no preset arrives with the preset the step gives one, holding the old
defaults under the step's name and description. One already here with that description and those
options is shared, so a second import adds none.

A file older than format 20 comes from before Write to Log File decided for a run, when every run
wrote its log file. Its presets and schedules of the 15 tasks whose default was off arrive with the
option on, through `V337SavedRunsWriteTheirLogFile::options()`, as that schema step rewrote the
stored ones, because off was their default rather than a person's choice. On every other task off was
chosen, so it arrives as written. A file of format 20 or later arrives as written.

A task preset, a schedule, and a trigger carry `options_version`, the version of the options they
were saved in, and a row without it is of the first version. The import reads each preset's and
schedule's options through what each option declares it was before, as every saved set is read, so a
file from before Finished Output arrives with its Auto-accept Output switch as Install or Always
Wait, and a file of any version arrives with the option names and defaults this version has, as
TASK_ENGINE.md [Saved options across versions](TASK_ENGINE.md#saved-options-across-versions) says.
A preset or a trigger whose name Tabularr made from its task's name carries `name_kind`,
`name_prefix`, and `name_suffix`, and the import draws the name with the task's name here, so it
matches the preset or trigger here that followed a rename of the task. A row without them is matched
by its name, and one whose name has the exact shape of such a name with the task's name here is
marked as one.

### What a file names

A row ID is local to one installation, so no file holds one. A file holds what the row is, and an
import looks that up.

| What | Where it is held | In a settings file | In a file of its own |
|---|---|---|---|
| A library | `library_ids` and `library_id` of a task, Default Library, a rule on Library of a filter preset, a style preset, and a tag rule, and a notification's conditions | Its config key, with its name | Its name |
| A connection | `connection_ids` of Sync Title Tags, and any option that suggests the connections | Its config key and type, with its name | Its name and type |
| A rename preset | `preset_id` of Rename from Template | Its name | Its name |
| A task preset | A schedule and a trigger | Its `builtin_key` or `uid`, with its name | Nothing holds one |
| A record of this installation, such as a trashed copy or a finished run | An option of a task the app launches itself | Nothing, and an option that holds one is refused | Nothing |

`ReferenceIndex` is the one rule for what a file's reference means here, and `ReferenceDirectory`
reads what there is to name. A key decides where the file gives one, so a renamed library is found,
and a built-in preset key that a newer built-in `replaces` finds that newer one.
A key and a name that belong to two different libraries here name neither. A name decides
otherwise, the exact one first and then one that differs in letter case alone. A name that two have
names neither, here or where the file was written, and the report says which.

The libraries the `config` group brings follow the same order in
`ConfigBundleSection::importLibraries()`. The ID decides, and a library whose ID this installation
does not have goes onto the library of the same name, because a save of the libraries finds a row
by its name when no row has the ID, so a second library of one name
would take over the first one's row and its files. A connection is matched by its ID alone, and one
with a new ID arrives switched off and without a key, whatever it is named.

| What is not here | What the import does | Why |
|---|---|---|
| A member of a list in a task's options or Default Library | Leaves the member out | The rest covers less than the list did |
| Every member of such a list, or a single one | Leaves the task preset, schedule, or trigger out, and Default Library keeps its value | An empty list covers every library or connection |
| The preset a schedule or trigger names, a rename preset the file holds and the import left out among them | Leaves the schedule, the trigger, or the task preset out | Without it the run takes the task's defaults, which cover more. A preset of the same `uid` that was here before holds other options, so it is no substitute |
| A library a filter or tag rule names | Leaves the filter or tag rule out whole | The rule without the name matches other files, and more of them |
| A library a style or its Only When names | Leaves the style out, and the preset with its last one | The style without the name marks more |
| A library of a notification's condition | Leaves the library out, and the event with its last one | An empty list is every library |

Import Complete names each one with the option or rule that names it. Both kinds of file are read
alike, and [What a plain file leaves off](#what-a-plain-file-leaves-off) then decides the switches.

- A task option declares what it holds IDs of with `RowReference` in its schema, or by suggesting the
  connections, and `TaskOptionReferences` then covers it, a script task's included. The file holds what the IDs name under
  `references`, beside `options`.
- A field whose values are libraries declares it with its `lookup_type`, and `LibraryRuleReferences`
  covers its rules. A rule's `values` are names in a file and `by` says so. `keys` holds the config
  keys beside them, in a settings file alone.
- A style on Library and on another column leaves as two styles, because its values are libraries on
  one and text on the other.
- A value without its mark is a row ID, in a file from an earlier version or one edited by hand. It is
  never used, and what holds it is left out and named.
- A list of presets, options, what options name, or paths that cannot be read whole, as a hand edit
  can leave one, leave their row out. Without a part of it the row runs over more. A blank path beside
  another path is dropped.
- A task the writing installation lacks declares nothing, so its `library_ids` and `connection_ids`
  leave as rows that are gone.
- `NAMED_ROWS_VERSION` is the first format that names them. An older app refuses it.

A backup carries the libraries, connections, and presets with the IDs that name them, so a restore
changes none of them. After a restore of a backup that holds no settings, the database keeps the rows
of its own libraries and connections under their IDs. What this installation does not have is marked
removed, and what it has beside them takes new IDs. An ID is never another row's, so a preset then
names a removed library and covers nothing.

### Sealed files

A sealed file carries a whole setup to a new installation, secrets included. The Export
Settings dialog's Encrypted Parts offer two more groups, both off by default,
and either one makes the file a sealed one. `SettingsBundleService::exportSealedBundle()`
builds it, and nothing else does, because `normalizeGroups()` drops both groups from a plain
export.

| Group | Source | Carries |
|---|---|---|
| `secrets` | `SecretsBundleSection` | Each connection's `api_key` and switch, with an empty key for a type whose `ApiKeyUse` is not `Required`, each notification target's secrets and switch, the first `users` row with its `password_hash`, every API token that is neither internal nor revoked, and each trigger's token and switch |
| `machine` | `MachineBundleSection` | The `global_config` keys in `machineGlobalKeys()`: folders, tool paths, `server.*`, `security_*`, `library_read_only`, and `tasks_outside_libraries` |

`SettingsBundleCipher` seals the bundle's JSON with a password of at least 12 characters. Only
sealing checks the length, so a file sealed under an earlier minimum still opens.

| Part | Choice |
|---|---|
| Key | PBKDF2-HMAC-SHA256, 600,000 rounds, a random 16-byte salt, 64 bytes out |
| Cipher | AES-256-GCM with a random 12-byte IV and a 16-byte tag, from PHP's OpenSSL extension |
| Bound header | The outer `version` and every header field, `exported_at` included, as GCM's associated data |
| Password check | An HMAC of a fixed label under the key's second half, so a wrong password reads apart from a changed file |

The outer `version` is `SettingsBundleService::SEALED_VERSION`, above every plain format, so an
app older than sealing refuses the file and asks for an upgrade. The plaintext inside is an
ordinary bundle. An open refuses a header that asks for fewer than 100,000 or more than
10,000,000 rounds, so a hand-edited file cannot pin a worker.

The import applies `secrets` and `machine` only from a file its password opened. A plain file
carrying either group applies neither, and the report says so, so a file someone hands over
cannot plant an account or a token. The import dialog asks for a sealed file's password
first, and its Open File posts the file and the password to `POST /ui/settings/import/contents`.
`SettingsBundleService::sealedContents()` opens the file and answers each part's count, in the
shape `countBundle()` in settings-bundle.js gives for a plain file, so `describeCounts()` words
both alike. Nothing else from inside the file reaches the browser. The picker then offers every
part the file carries, `secrets` and `machine` included, and the import applies only the checked
ones, so an unchecked Secrets keeps this installation's account, tokens, and keys.

While sign-in is on, a sealed export and an import that may apply `secrets` or `machine` also
need the current sign-in password in `current_password`, because either group replaces the
account or the sign-in rules. `SettingsBundleService::mayApplySealedGroups()` decides the import
before the file is opened, and docs/SECURITY.md "The current password guards the account"
states the rule.

- Secrets apply after every other group, because each attaches to a connection, target, or
  trigger by ID or name. A secret with nothing to attach to is named in the report.
- The bundle's account replaces this installation's account. `upsertCredential()` bumps the
  session generation, so the person importing signs in again with the old password.
- A Script target keeps its switch off, because its file is approved on the machine that runs it.
- `machine` applies last. A folder that does not exist here, or a tool `ToolLocator` refuses,
  keeps the local value and is named in the report. A sign-in method that asks for a password,
  and `security_network_access`, keep their local values while this installation has no
  account, so an import cannot lock its reader out.
- The sign-in method, network access, trusted proxies, and allowed networks stay local together
  when, read with this installation's own values, they would refuse the device importing the
  file. The controller asks `NetworkAccessGuard::refusalUnder()`, the check behind the Security
  page's own save.
- On a Desktop Server whose `server.listen` is `network`, those four and
  `security_authentication_required` stay local together when the file's sign-in would leave a
  network visitor signed out. `keepSignInADesktopNetworkNeeds()` applies the rule the Security
  page's Reachable From check applies, docs/SECURITY.md "Who can connect".
- An import over plain HTTP keeps `security_network_access` local when the file would turn
  Local Network Only into Anywhere, because the Security page saves that change over plain HTTP
  only once the saver confirms it. The rest of the four still travel. The controller passes
  `PlainHttpVisitor::requestIsEncrypted()`, and `keepNetworkAccessPlainHttpLeavesLocal()`
  applies the rule.
- Server keys take effect on the next start, which renders the Caddyfile again. A `server.port`
  from the file arrives with the rest, because the app publishes its live updates to the hub on
  `server.port`, so no other key has to follow it, and Import Complete names the port Tabularr
  listens on after the restart. In a container `server.port` never arrives, because the image's
  port mapping publishes the port the container listens on, and a container that moved to the
  file's port would answer on no port the host publishes. `MachineBundleSection::keepPortOutsideAContainer()`
  applies the rule from `WatchLimitAdvice::inContainer()`, and Import Complete names it as kept.

`MachineBundleSection::NEVER_TRAVELS` holds what no file carries: `db_dir`, `data_dir`, every
`mercure_*` key, `server.listen`, `security_allowed_host_names`, `plex_provider.enabled`,
`plex_provider.host`, `security_claim_code`, and `SettingsRegistry::HAND_EDITED_KEYS`. A new installation
makes its own hub keys and JWT secrets, and writing `db_dir` would move the database the import
is writing into. `server.listen` is what a Desktop install answers, decided on that computer
against its own sign-in, so a file from a server never opens a Desktop install to the network.
`security_allowed_host_names` lists names that reach this computer, so a file never refuses the
page importing it. `plex_provider.enabled` opens an address that asks for no sign-in, so no file opens
it, and the address's key is in no setting. `plex_provider.host` is the address Plex reaches this
installation at, which no other installation shares. `security_claim_code` is decided before an
installation's first start, so a file arrives too late to change it.
`MachineBundleSectionTest` fails when a file-backed key is in none of the three lists, or in two.

### What never travels

`SettingsBundleService::LEFT_OUT` is the Export Settings dialog's Left Out of This File, in
three groups. Each names in `carried_by` the sealed group that adds its items, or null for what
no file carries, and the dialog hides a group while its sealed group is checked, so the list
describes the file the checked boxes make. `SettingsBundleService::leftOut()` gives the groups for a
set of sealed groups.

| Withheld | Added by | Mechanism |
|---|---|---|
| Sign-in account and API tokens | `secrets` | No plain group reads `users` or `api_tokens`. An imported trigger arrives switched off until a token is chosen for it. |
| Connection API keys | `secrets` | `ConfigBundleSection::export()` removes `api_key` from every connection, and with it `signed_in_key_sha256`, the record of a key a sign-in created, and `signed_in_device`, the device a Plex sign-in registered, which an import keeps on a connection that keeps its key. |
| Notification addresses | `secrets` | `NotificationTargetBundleSection::export()` reads no target's secrets. A new target arrives switched off until an address is entered, and an existing one keeps its own. A Script target carries its file's name and never the fingerprint switching it on approved, so it arrives switched off, and an existing one given another file is switched off. |
| Folders, tool paths, server keys, and security policy | `machine` | `ConfigBundleSection::PORTABLE_GLOBAL_KEYS` is an allowlist, and the `settings` group filters every key in `fileBackedKeyLookup()`. Both are checked again on import. |
| Hub keys, the database and data folders, the Tabularr Metadata Provider, the claim code switch, hand-edited keys | Nothing | `MachineBundleSection::NEVER_TRAVELS`. |
| Run state | Nothing | `isNonPortableSettingKey()` filters `migration.*`, `repair.*`, `*.migration.*`, `config_sync.*`, the update-check state, `app.last_seen_version`, `app.install_id`, what the bulk-deletion guard remembers, the starter presets marker, whether the run of Fetch Other Orders that an update owes is still to come, the Setup steps saved here, the library selection, and two retired blobs, on export and on import. |
| The library | Nothing | No group exports the media tables. A database backup does that. |

The allowlist is the safety property. A `global_config` key added later stays out of bundles
until someone adds it, and a hand-edited bundle cannot plant a `db_dir` in the `config` group.

Run state is filtered because a completion marker records work done on the source machine.
Imported onto a machine that has not done that work, it skips the work permanently, on data
that still needs it. The last started version is filtered because the next start compares
it with the running build, and a version from another build records an update that never
happened.

`api_key` is absent rather than blank. A blank key reads as a connection with no key, and the
importer could then not tell a redaction from the truth.

### Import

An import is additive. Every group upserts, nothing is deleted, and a row missing from the
bundle leaves the local one alone. Mirror-restore semantics belong to the database backup on
the same page.

- The import scope is a list of groups. An empty scope applies every group the file carries,
  which is what a JSON API client gets. A group the file carries and the scope leaves out is
  named in the report as left out at the user's request.
- The `config` group lands first, in a fixed order. The mount map comes before the libraries,
  whose paths are normalized against it, and the connections come before the libraries, whose
  paths may name them.
- A connection keeps the path mappings and scan requests it has here when the bundle's row
  carries none. It keeps what it permits the app to change whatever the row carries. A new one, and one
  the bundle moves to another address, permits nothing.
- A connection this installation has keeps its key and its enabled state while the bundle keeps
  its address, and arrives disabled where the bundle moves it. A new one whose service needs no
  API key takes the bundle's switch, and any other new one arrives disabled with no key. The
  template's placeholder key does not count as a key.
- Libraries are saved without requiring their paths to exist, because a bundle exists to seed a
  machine that is not set up yet. The report lists every missing path.
- The saved presets land before the task presets and the schedules, whose options name rename presets.
- A schedule travels by natural key. A system schedule matches on `system_key` and takes only
  its cadence and enabled state. A user schedule upserts by name, and of several with one name the
  row takes the one that already does what it says. The run history never travels, and
  `next_due_at` is recomputed for a schedule the import writes.
- A plain file starts no work by itself, as "What a plain file leaves off" below says. A sealed
  file sets each switch, and the next Sync Title Tags applies a tag rule it brings on to every title.
- The six settings that hold a preset choice travel by preset name through
  `PresetSelectionSettings`, because a carried row ID would select a different preset on the
  receiving machine. They are the three "last used preset" settings and the three defaults,
  `ui.default_column_preset`, `ui.default_filter_preset`, and `ui.default_style_presets`. The
  exported value is the setting's word for no preset with the names beside it, and the import
  resolves the names after the `ui_presets` group lands. A setting's own words, such as
  `last_used`, `__none__`, and `__all__`, travel as they are. A default whose presets are all gone
  travels as `__none__`, which is what the Media Table makes of it.
- A preset name this installation does not have is left out and named in the report. When none of
  a setting's names is here, a last-used setting lands on no preset and a default keeps the value
  it has here. An exact name wins over one that differs in letter case.
- A row ID in an older file is not read. A last-used setting lands on no preset. A default keeps
  the value it has here, and the report names it.
- A file written before the Titles view was renamed to Posters names the view's poster size and
  column preset by their earlier keys and holds `titles` as a view. `V252PostersView::currentSetting()`
  gives each row the key and the value it has now, as schema step 252 does for a database, and the
  format number was not raised at the rename, so such a file is told by its content.
- `tag_workspace` presets do not travel, because their config holds this installation's
  `ui_presets` row IDs.
- A column, filter, or style preset carries `hidden`, and the import applies it to the preset it
  writes. A row without it leaves an existing preset as it was and adds a new one shown.
- A preset that has an author carries `source`, as PRESET_TEMPLATES "A preset's source" has it, which the import keeps on the preset
  it writes. It is what a file says, whoever said it before. A row without one, or with one this version cannot read, imports as any
  other and leaves no note.
- A preset passes the checks of PRESET_TEMPLATES "Preset checks". A style or column preset is
  written without the parts this version does not know, a filter with a rule it cannot apply is
  left out, and the report names each. A column, filter, or style preset carries the `version` of its
  shape. An earlier one is converted and a later one is left out and named, as PRESET_TEMPLATES "Preset
  files" says.
- The Automatic sentinel travels as the word `auto`, so the receiving machine sizes the value
  for itself.

A group that fails stops the import. The groups before it stay applied, and the failure names
them with their counts and says that the failing group may be applied in part. It also names
each schedule, trigger, and tag rule the import left off before it stopped.

### What a plain file leaves off

A plain file can only turn a schedule or trigger off. Whatever it adds or changes arrives turned
off, and so does a tag rule it adds. `ImportSwitchedOff` names each one with its reason. The summary's
`switched_off` holds them, and Import Complete lists them under Schedules, Triggers, and Tag Rules
Switched Off.

| What the file does | State after the import |
|---|---|
| Adds a user schedule | Off |
| Holds a user schedule of a task that cannot run on a schedule | Off, from an encrypted file too, with the reason in the summary |
| Holds a user schedule whose preset sets an option the task refuses on a schedule, such as an Edit Tracks rule that removes a track by its position | The state the other rows give it, with a note in the summary that it does not run until its preset changes, because the scheduler skips its runs |
| Holds a user schedule whose own options set an option the task refuses on a schedule | The state the other rows give it, without the own options the task refuses, so the schedule takes those options from its preset or from the task's defaults and runs. `TaskScheduleRefusal::ownOptionsToLeaveOut()` names them, and the summary's note names each by its label. When the preset alone is refused, nothing is left out and the note says the schedule does not run until its preset changes |
| Changes a user schedule's task, presets, options, paths, or cadence | Off |
| Changes a built-in schedule's cadence or mode | Off, with the new cadence |
| Changes nothing a schedule does | As it is here, or off when the file holds it off |
| Adds a trigger | Off, with no token |
| Gives a trigger another source, task, or presets | Off, with the token it has here |
| Holds a trigger of a task a trigger cannot start | Off, from an encrypted file too, with the reason in the summary |
| Gives a task preset other options, by `uid` or by name | Every schedule and trigger that uses it is off, whether the file holds it or not |
| Moves a connection's tag sync onto a schedule of its own | That schedule is off |
| Adds a tag rule | Off |
| Holds a tag rule of a name this installation has | As it is here, conditions and switch |
| Adds a safety policy or a tag link | As the file has it |

Options are compared by `JsonEquality`, so an order of keys changes nothing. An Automatic schedule
derives its day count here, so only its anchor and its mode count. The users of a changed preset are
switched off before the preset is written.

A plain file's schedule is refused by name when its task does not exist here, or when its new
interval is under `schedules.minimum_interval_minutes`. The floor is the one the import began with,
so a file that lowers it lowers it for the next import.

The import answers with `ImportOutcome`, a dialog listing every group's count, zeros included,
every missing library path and every connection that needs a key. The page reloads when the
dialog closes. A reload in the import response itself would discard the report before anyone
read it.

## The guards

| Guard | What it refuses |
|---|---|
| `SettingReadMustUseRegistryDefaultRule` | A registered key read with an inline default, and a registered scalar `getByKey()` read under `App\Web` outside its named allowlist. |
| `SettingReadMustMatchItsStoreRule` | A `file` key read through `setting*()`, and a `db` key read through `fileSetting*()`. |
| `SettingsKeyOwnershipTest` | A key the app reads with no registry row, and a row nothing reads. |
| `SettingDefaultsStoreTest` | A `file` key missing from the template's `global_config`, and a `db` key present there. |
| `TunableConstOwnershipTest` | A tunable-shaped constant declared outside the registry without an allowlist entry. |
| `AutoCapableSettingTest` | An auto-capable `db` key of type `int`, whose sentinel the repository would cast to 0. |
| `SettingsSaveControllerStoreRoutingTest` | A file-backed save that writes `app_settings`, a `db` save that changes config.json, an omitted key that is blanked, and an unknown or internal key on the single-key route. |
| `ConfigSettingsHydratorTest` | A bumped namespace that does not reload, and a failed load that resets values. |
| `ConfigJsonStoreTest` | A write that does not bump `CONFIG_GLOBAL`, a file that does not end in a line feed, and an invalid edit that reaches disk. |
| `SettingsBundleNamedRowsTest`, `TaskOptionReferencesTest`, `LibraryRuleReferencesTest`, `ReferenceIndexTest` | A row ID that leaves or is used, a library, connection, or preset that lands on another one, and a list, filter, style, or schedule that covers more without one. A setting or a filter field that holds row IDs and is not covered. |
| `TaskOptionSchemaContractTest` | A task option that holds row IDs and does not declare their kind. |
| `SettingsBundleServiceTest`, `ConfigBundleSectionTest`, `PresetSelectionSettingsTest` | A withheld key that leaves or lands, a schedule or trigger a plain file leaves on, a selection carried as a row ID, a new connection that lands enabled, a sealed group in a plain export or applied from a plain file, favorites that stay in `settings`, and a left-out group an encrypted part does not drop. |
| `SettingsBundleCipherTest`, `SecretsBundleSectionTest`, `MachineBundleSectionTest` | A sealed file holding plaintext, a wrong password or a changed file that opens, a secret that does not round-trip, and a config.json key placed in no list. |
| `tests/js/settings-bundle.test.js` | The dialogs' group detection, the import scope picker, the report, and a left-out list that does not follow the checked encrypted parts on the rendered dialog. |
