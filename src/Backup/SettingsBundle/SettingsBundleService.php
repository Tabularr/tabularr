<?php

declare(strict_types=1);

namespace App\Backup\SettingsBundle;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Migration\LibraryMediaServersMigration;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Core\Database\Migration\PresetShapes;
use App\Core\Database\Migration\Steps\V133TaskKeys;
use App\Core\Database\Migration\Steps\V145SameTrackRules;
use App\Core\Database\Migration\Steps\V155TaskPresetBuiltIns;
use App\Core\Database\Migration\Steps\V160MediaTableSettings;
use App\Core\Database\Migration\Steps\V161VersionTagPrefix;
use App\Core\Database\Migration\Steps\V198StyleColumns;
use App\Core\Database\Migration\Steps\V200AskConnectionsToRescan;
use App\Core\Database\Migration\Steps\V209TrackCountZeros;
use App\Core\Database\Migration\Steps\V238TaskOptionKeys;
use App\Core\Database\Migration\Steps\V245FolderRowStyle;
use App\Core\Database\Migration\Steps\V252PostersView;
use App\Core\Database\Migration\Steps\V254TaskCatalogNames;
use App\Core\Database\Migration\Steps\V271LockTaskNames;
use App\Core\Database\Migration\Steps\V274TvdbTaskName;
use App\Core\Database\Migration\Steps\V302ShortenLongPaths;
use App\Core\Database\Migration\Steps\V303RenameFilesTaskName;
use App\Core\Database\Migration\Steps\V310EpisodeOrderGroupRules;
use App\Core\Database\Migration\Steps\V326TaskDefaultsMatchTheirNames;
use App\Core\Database\Migration\Steps\V337SavedRunsWriteTheirLogFile;
use App\Core\Database\Migration\Steps\V343FinishedOutputValues;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\RowReference;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\JsonEquality;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Merge\ScanOwedMergeRepository;
use App\Library\References\ReferenceDirectory;
use App\Library\References\ReferenceIndex;
use App\Library\TitleTags\TitleTagConfigurationTransfer;
use App\Library\TitleTags\TitleTagImportSwitchedOff;
use App\MediaTable\Presets\AdditionalFiles;
use App\MediaTable\Presets\LibraryRuleReferences;
use App\MediaTable\Presets\MediaControlRegistry;
use App\MediaTable\Presets\PresetFile;
use App\MediaTable\Presets\PresetFileReader;
use App\MediaTable\Presets\PresetNote;
use App\MediaTable\Presets\PresetSelectionSettings;
use App\MediaTable\Presets\PresetSource;
use App\MediaTable\Presets\StylePresetRepository;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Scheduling\AutomaticScheduleInterval;
use App\Scheduling\Models\Schedule;
use App\Scheduling\Models\ScheduleCadence;
use App\Scheduling\ScheduleClock;
use App\Scheduling\ScheduleIntervalFloor;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\ScheduleSeeder;
use App\Scheduling\TitleTagSyncSchedules;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\SavedTaskOptions;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskOptionReferences;
use App\Tasks\Execution\TaskOptionReferencesRead;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskScheduleRefusal;
use App\Tasks\Naming\GeneratedName;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerHookPath;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\Triggers\TriggerUid;
use App\Updates\UpdateStateRepository;

/**
 * The single owner of the settings bundle, the portable JSON file that carries this
 * installation's configuration to another one. The JSON API and the Import dialog both call
 * it, so the format has one definition.
 *
 * A bundle carries configuration a user authored: preferences, favorites and recent paths,
 * task presets, schedules, triggers, saved UI presets, and, when the `config` group is asked
 * for, the portable part of config.json. See {@see ConfigBundleSection}. It does not carry
 * four things.
 *
 * config.json-owned keys in the `settings` group do not travel. `db_dir`, `log_dir`,
 * `mercure_*` and the rest are per-machine infrastructure. They are filtered on export and
 * rejected on import, because an older bundle can still contain them as shadow rows. The
 * `config` group carries its own allowlist that excludes every directory and every secret.
 *
 * Credentials do not travel: `users`, `api_tokens` and every connection `api_key`.
 *
 * Run state and one-shot markers do not travel. See {@see NON_PORTABLE_SETTING_KEYS}. A
 * `repair.*` or `migration.*` row records that the work has already been done here, and
 * importing one onto an installation that has not done it skips that work forever.
 *
 * `tag_workspace` UI presets do not travel. Their config stores `column_preset_id` and
 * `style_preset_ids` as this install's `ui_presets` row ids, and on another install those
 * ids resolve to different presets, which is worse than the workspace being absent. The
 * settings that hold a preset choice carry the same hazard and are handled rather than
 * dropped. See {@see PresetSelectionSettings}.
 *
 * Import is additive. Every group upserts and nothing is deleted, so a row missing from
 * the bundle does not remove the local one. Mirror-restore semantics belong to the system
 * backup/restore feature on the same settings page, which does it atomically at the file
 * level.
 *
 * Not `final`, for the same reason {@see \App\Backup\BackupService} is not: SettingsBackupController's
 * tests double this boundary to check the HTTP adaptation without standing up five
 * repositories, and the bundle semantics are covered directly by this class's own tests.
 *
 * A sealed file is the exception for moving to a new installation. {@see exportSealedBundle()}
 * adds the {@see SEALED_GROUPS}, secrets and this machine's settings, and encrypts the whole
 * file with a password through {@see SettingsBundleCipher}. An import applies those groups only
 * from a file it opened that way, so a plain file cannot plant an account or a token.
 *
 * A plain file also starts no work by itself. Each schedule and trigger it adds or changes
 * arrives off, and {@see ImportSwitchedOff} names it. A sealed file keeps its own switches.
 *
 * @phpstan-type BundleSummary array{settings:int, paths:int, task_presets:int, schedules:int, triggers:int, trigger_urls:list<array{name:string, old_path:string, new_path:string}>, switched_off:list<array{kind:string, name:string, reason:string}>, notifications:int, ui_presets:int, tags:string, config:array{libraries:int, connections:int, global:int, missing_paths:list<string>, keys_needed:list<string>}, sealed:bool, secrets:int, machine:int, skipped:list<string>, replaced_presets:list<string>}
 */
class SettingsBundleService
{
    /** The settings the merged values of every title follow, so an import that moves one owes a merge. */
    private const array MERGE_SETTINGS = [MetadataSourcePrecedence::SETTING_KEY, MetadataSourcePrecedence::FIELD_SETTING_KEY, 'metadata.use_original_title'];

    /** The format this class writes. {@see importBundle()} still reads version 1. */
    public const int BUNDLE_VERSION = 21;

    /**
     * The format a sealed file declares outside its ciphertext. It is above every plain
     * format, so an app older than sealing refuses the file and asks for an upgrade.
     */
    public const int SEALED_VERSION = 21;

    /** The first format that carries schedules under their own key. */
    private const int SCHEDULES_VERSION = 2;

    /** The first format that names a task by its key rather than by its id. */
    private const int TASK_KEYS_VERSION = 3;

    /** The first format whose filter presets hold their rules and default Also Show mode. */
    private const int FILTER_PRESET_OBJECT_VERSION = 4;

    /** The first format in which only Same rules share a track. */
    private const int SAME_TRACK_VERSION = 5;

    /** The first format that carries triggers. An older app refuses it rather than dropping them. */
    private const int TRIGGERS_VERSION = 6;

    /**
     * The first format that matches task presets on their portable id. A schedule or trigger
     * row lists its presets under `presets`, and an older row names them under `preset_names`.
     */
    private const int PRESET_UIDS_VERSION = 7;

    /**
     * The first format written after the version-tag prefix default became TB. An older
     * bundle comes from an install that tagged files MB whenever it stored no prefix.
     */
    private const int TB_PREFIX_VERSION = 8;

    /** The first format that carries notification targets. An older app refuses it rather than dropping them. */
    private const int NOTIFICATIONS_VERSION = 9;

    /**
     * The first format whose chat and push targets carry the facts and template each event's
     * message uses. An older app refuses it rather than dropping them.
     */
    private const int MESSAGE_CHOICES_VERSION = 10;

    /**
     * The first format that carries favorites and recent paths as their own group. An older
     * file holds them as rows of the `settings` group, and an older app refuses this format
     * rather than dropping them.
     */
    private const int PATHS_VERSION = 11;

    /** The first format whose styles list their columns. An older app refuses it rather than dropping them. */
    private const int STYLE_COLUMNS_VERSION = 12;

    /** The first format with one rescan task and one rescan option. An older app refuses it rather than dropping them. */
    private const int ASK_CONNECTIONS_VERSION = 13;

    /**
     * The first format whose rules ask for a track count of none as 0. An older app would read
     * such a rule as matching nothing, and refuses it.
     */
    private const int TRACK_COUNTS_VERSION = 15;

    /**
     * The first format that names the libraries, connections, and rename presets that options,
     * rules, and Default Library hold. An older app would read such an option as naming none, and
     * refuses it. The row ids of an older file are never used.
     */
    private const int NAMED_ROWS_VERSION = 16;

    /**
     * The first format that stores task options under the keys their labels name. An older
     * file's options are read as schema step 238 rewrote the stored ones, and an older app
     * refuses this format rather than dropping them.
     */
    private const int OPTION_KEYS_VERSION = 17;

    /**
     * The first format whose schedules may run weekly or monthly and carry `run_days` and
     * `start_date`. An older app would read such a schedule as daily, and refuses it. A built-in
     * schedule of an older file that holds the cadence it was seeded with arrives on the days
     * it is seeded with now, as schema step 250 moves an install's own rows.
     */
    private const int CALENDAR_VERSION = 18;

    /**
     * The first format written after seven tasks turned their extra work off by default. An older
     * file comes from an install whose presets, schedules, and triggers of those tasks did that
     * work wherever they left the option out, so its presets arrive with each such option on and
     * a schedule or trigger of such a task with no preset arrives with one, as schema step V326
     * gave the stored ones.
     */
    private const int TASK_DEFAULTS_VERSION = 19;

    /**
     * The first format written after Write to Log File decides for a run. An older file comes from
     * an install where the option did nothing and fifteen tasks had it off by default, so a preset
     * or a schedule of one of them that holds it as off arrives with it on, as schema step V337
     * turned it on in the stored ones.
     */
    private const int LOG_FILE_VERSION = 20;

    /**
     * The first format written after Auto-accept Output became Finished Output. An older file
     * holds the switch, so its setting arrives with Finished Output in its place, on as Install and
     * off as Always Wait, as schema step V343 moved the stored one. Its presets and schedules are
     * read through the earlier name Finished Output declares, as every saved set of options is.
     */
    private const int FINISHED_OUTPUT_VERSION = 21;

    /**
     * Marks a bundle whose task preset descriptions a person wrote. A bundle without it holds
     * the task description each preset copied when it was made, which V155 cleared, so an
     * import leaves those out. An older app ignores the key, so the format stays the same.
     */
    private const string WRITTEN_DESCRIPTIONS = 'preset_descriptions_written';

    public const string GROUP_SETTINGS = 'settings';
    public const string GROUP_PATHS = 'paths';
    public const string GROUP_TASK_PRESETS = 'task_presets';
    public const string GROUP_SCHEDULES = 'schedules';
    public const string GROUP_TRIGGERS = 'triggers';
    public const string GROUP_NOTIFICATIONS = 'notifications';
    public const string GROUP_UI_PRESETS = 'ui_presets';
    public const string GROUP_TAGS = 'tags';
    public const string GROUP_CONFIG = 'config';
    public const string GROUP_SECRETS = 'secrets';
    public const string GROUP_MACHINE = 'machine';

    /**
     * The groups only a sealed file carries, in the order the export dialog lists them. They
     * are outside {@see GROUPS}, so a plain export cannot name them.
     *
     * @var list<string>
     */
    public const array SEALED_GROUPS = [self::GROUP_SECRETS, self::GROUP_MACHINE];

    /**
     * Every group, in the order the export dialog lists them.
     *
     * @var list<string>
     */
    public const array GROUPS = [
        self::GROUP_SETTINGS,
        self::GROUP_PATHS,
        self::GROUP_TASK_PRESETS,
        self::GROUP_SCHEDULES,
        self::GROUP_TRIGGERS,
        self::GROUP_NOTIFICATIONS,
        self::GROUP_UI_PRESETS,
        self::GROUP_TAGS,
        self::GROUP_CONFIG,
    ];

    /**
     * What each group is called on screen: in the export picker, the import picker, the
     * import report and the "left out at your request" note an import writes.
     *
     * @var array<string, string>
     */
    public const array GROUP_LABELS = [
        self::GROUP_SETTINGS     => 'Settings',
        self::GROUP_PATHS        => 'Favorites & Recent Paths',
        self::GROUP_TASK_PRESETS => 'Task Presets',
        self::GROUP_SCHEDULES    => 'Schedules',
        self::GROUP_TRIGGERS     => 'Triggers',
        self::GROUP_NOTIFICATIONS => 'Notifications',
        self::GROUP_UI_PRESETS   => 'Saved Presets',
        self::GROUP_TAGS         => 'Title Tags',
        self::GROUP_CONFIG       => 'Libraries & Connections',
        self::GROUP_SECRETS      => 'Secrets',
        self::GROUP_MACHINE      => "This Machine's Settings",
    ];

    /** A group's on-screen name, falling back to the raw key for anything unknown. */
    public static function groupLabel(string $group): string
    {
        return self::GROUP_LABELS[$group] ?? $group;
    }

    /**
     * What a file leaves out, in the groups the Export dialog lists under Left Out of This
     * File. `carried_by` names the sealed group that adds a group's items to an encrypted
     * file, and null marks what no file carries. The dialog shows a group only while its
     * sealed group is unchecked, so every line is true for the file the checked boxes make.
     *
     * Each item's `id` is the dialog's icon key. What withholds each item:
     *
     *  - `secrets` items. {@see exportSettings()} filters through
     *    {@see SettingsStoreReader::fileBackedKeyLookup()}, no plain group reads `users` or
     *    `api_tokens`, {@see ConfigBundleSection::export()} unsets every `api_key`, and
     *    {@see NotificationTargetBundleSection::export()} reads no target's secrets.
     *  - `machine` items. They are absent from {@see ConfigBundleSection::PORTABLE_GLOBAL_KEYS},
     *    an allowlist, and {@see MachineBundleSection::machineGlobalKeys()} adds them.
     *  - The rest. {@see MachineBundleSection::NEVER_TRAVELS}, {@see isNonPortableSettingKey()},
     *    and no group exports a media table.
     *
     * @var list<array{carried_by: ?string, heading: string, items: list<array{id: string, label: string, detail: string}>}>
     */
    public const array LEFT_OUT = [
        [
            'carried_by' => self::GROUP_SECRETS,
            'heading'    => 'Secrets adds these',
            'items'      => [
                ['id' => 'account', 'label' => 'Sign-in account and API tokens', 'detail' => 'A new trigger stays switched off until you choose a token and switch it on.'],
                ['id' => 'api-keys', 'label' => 'Connection API keys', 'detail' => 'A new connection stays switched off until you enter its key and switch it on.'],
                ['id' => 'addresses', 'label' => 'Notification addresses and secrets', 'detail' => 'A new target stays switched off until you enter its address and switch it on.'],
            ],
        ],
        [
            'carried_by' => self::GROUP_MACHINE,
            'heading'    => "This Machine's Settings adds these",
            'items'      => [
                ['id' => 'folders', 'label' => 'Folders and tool paths', 'detail' => 'Backup, log, trash, temporary, and transcode folders, and tool paths.'],
                ['id' => 'server', 'label' => 'Server settings', 'detail' => 'Port, workers, threads, and memory and time limits.'],
                ['id' => 'rules', 'label' => 'Sign-in and network rules', 'detail' => 'The rules under ' . SettingsPath::Security->value . '.'],
            ],
        ],
        [
            'carried_by' => null,
            'heading'    => 'Every installation keeps its own',
            'items'      => [
                ['id' => 'hub', 'label' => 'Hub keys, data folders, and host names', 'detail' => 'The Mercure hub address and keys, the database and data folders, Reachable From, Allowed Host Names, and the Tabularr Metadata Provider.'],
                ['id' => 'hand-edited', 'label' => 'Hand-edited settings', 'detail' => 'Settings changed only in config.json, such as Development Mode.'],
                ['id' => 'run-state', 'label' => 'Run state', 'detail' => 'Migration and repair markers, and run history.'],
                ['id' => 'library', 'label' => 'Library', 'detail' => 'The records of files, titles, MediaInfo, work folders, and task runs. A backup copies them, and nothing copies the media files.'],
            ],
        ],
    ];

    /**
     * The `app_settings` keys the `paths` group carries, each with the name its list takes in
     * the file. The `settings` group leaves them out. `PathNavRepository` owns the lists.
     *
     * @var array<string, string>
     */
    public const array PATH_KEYS = [
        'path_nav_favorites'    => 'favorites',
        'path_nav_recent_paths' => 'recent',
    ];

    /**
     * The left-out groups of a file carrying these sealed groups. No sealed group describes
     * a shareable file.
     *
     * @param list<string> $sealedGroups
     * @return list<array{carried_by: ?string, heading: string, items: list<array{id: string, label: string, detail: string}>}>
     */
    public static function leftOut(array $sealedGroups): array
    {
        return array_values(array_filter(
            self::LEFT_OUT,
            static fn(array $group): bool => $group['carried_by'] === null || !in_array($group['carried_by'], $sealedGroups, true),
        ));
    }

    /**
     * `app_settings` rows that hold this installation's state rather than its
     * configuration. They are filtered out of the `settings` group on export and rejected
     * on import.
     *
     * There are three kinds, and each was present in a real export.
     *
     *  - One-shot completion markers: `migration.*`, `repair.*` and `*.migration.*`. Each
     *    is a DONE_KEY a backfill or migration writes when it finishes. See
     *    {@see \App\Library\Identity\PeopleCreditRouter} and its siblings. Importing
     *    one onto an installation that has not run that work skips the work permanently, on
     *    data that still needs it. This is the one entry here that can corrupt the
     *    receiving installation rather than clutter it.
     *  - The config and database sync ledger, `config_sync.*`. `config_json_hash` and
     *    `config_json_mtime` describe the source machine's config.json, and on the target
     *    they are compared against a different file to decide whether a sync is due. See
     *    {@see \App\Library\Services\LibraryConfigSyncService::syncFromConfigIfNeeded()}.
     *  - Run history, `system.history_pruner_last_run`, and the two dead pre-`ui_presets`
     *    table blobs `ui.column_presets` and `ui.filter_presets`, which no code reads and
     *    which carry a second, stale copy of every preset with the source installation's
     *    row ids embedded.
     *  - `app.last_seen_version`, the version this installation last started. Carried from
     *    another build, it makes the next start record an update that never happened. See
     *    {@see \App\Web\Services\WebRuntimeBootstrapper::recordStartupEvents()}.
     *  - `library.missing_files_guard`, which names scans and folders of this library.
     *  - `episode_orders.fetch_owed`, whether an update owes this library a run of Fetch Other
     *    Orders. Carried to another installation, that one runs the task it does not owe, or
     *    skips the run it does.
     *  - `episode_orders.fetch_owed_retry_at`, when that run asks again the series that had no
     *    answer. Carried to another installation, that one waits for a run it does not owe.
     *  - `track_presets.template_copies_version`, how far this installation upgraded its
     *    unchanged copies of the track templates. Carried to another, that one skips the
     *    upgrade of copies it has not upgraded.
     *  - `title_tags.starter_copies_version`, how far this installation upgraded its
     *    unchanged copies of the starter Auto Tagging rules. Carried to another, that one skips
     *    the upgrade of copies it has not upgraded.
     *  - `app.install_id`, the name the NFO files of this installation carry. Carried to
     *    another, both take the other's files for their own.
     *  - `setup.saved_steps`, the Setup steps saved on this installation. Carried to another,
     *    a step shows set on that one's shipped defaults, which nobody saved in its Setup.
     *
     * Matching is by prefix and infix so that a new `repair.*` key added later is excluded
     * without anyone remembering to come back here.
     *
     * @var list<string>
     */
    public const array NON_PORTABLE_SETTING_KEYS = [
        'app.install_id',
        'app.last_seen_version',
        'episode_orders.fetch_owed',
        'episode_orders.fetch_owed_retry_at',
        'library.missing_files_guard',
        'media_table.starter_presets_pending',
        'setup.saved_steps',
        'system.history_pruner_last_run',
        'title_tags.starter_copies_version',
        'track_presets.template_copies_version',
        'ui.column_presets',
        'ui.filter_presets',
    ];

    /**
     * The library-selection keys, which hold `libraries` row ids. That table is rebuilt
     * from config.json on the receiving machine and renumbers, so a carried id selects
     * some other library; the control's own default (`__all__`) is the safe landing.
     *
     * Derived from {@see MediaControlRegistry} rather than written out, because it owns
     * every `media_table.*` name (a PHPStan rule enforces it). The second entry is the
     * pre-multi-value singular of the same key, still present in older databases.
     *
     * @return list<string>
     */
    private static function librarySelectionKeys(): array
    {
        $settingKey = MediaControlRegistry::descriptor('library')['settingKey'] ?? null;
        if ($settingKey === null) {
            return [];
        }

        return [$settingKey, rtrim($settingKey, 's')];
    }

    /**
     * @var list<string>
     *
     * `updates.state.` is this installation's record of what the last release-feed check
     * found: when it ran, what version it saw and whether it failed. Carrying that to
     * another machine tells it about a moment it did not live through, and can raise an
     * "update available" mark on an installation already newer than the version being
     * announced. Its configuration siblings `updates.feed_url` and `updates.channel` lack
     * the prefix and travel normally.
     *
     * The literal is not restated. {@see \App\Updates\UpdateStateRepository::KEY_PREFIX}
     * owns it, so renaming the keys there cannot start exporting them again.
     */
    private const array NON_PORTABLE_SETTING_PREFIXES = ['migration.', 'repair.', UpdateStateRepository::KEY_PREFIX];

    /** @var list<string> */
    private const array NON_PORTABLE_SETTING_INFIXES = ['.migration.'];

    /**
     * Whether a settings key is this installation's state rather than the user's
     * configuration. {@see NON_PORTABLE_SETTING_KEYS} explains each family.
     */
    public static function isNonPortableSettingKey(string $key): bool
    {
        if (in_array($key, self::NON_PORTABLE_SETTING_KEYS, true)
            || in_array($key, self::librarySelectionKeys(), true)) {
            return true;
        }
        foreach (self::NON_PORTABLE_SETTING_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }
        foreach (self::NON_PORTABLE_SETTING_INFIXES as $infix) {
            if (str_contains($key, $infix)) {
                return true;
            }
        }

        return str_starts_with($key, 'config_sync.');
    }

    /**
     * The groups an export includes when the caller names none.
     *
     * Which groups those are is an owner-tunable default, so it lives on
     * {@see SettingsRegistry} with every other app default rather than here. This class
     * owns the group vocabulary in {@see GROUPS}, and the registry owns which of it is
     * on.
     *
     * @return list<string>
     */
    public static function defaultGroups(): array
    {
        return array_values(array_intersect(self::GROUPS, SettingsRegistry::SETTINGS_BUNDLE_DEFAULT_GROUPS));
    }

    public function __construct(
        private readonly AppSettingsRepository      $appSettingsRepository,
        private readonly TaskPresetRepository       $taskPresetRepository,
        private readonly ScheduleRepository         $scheduleRepository,
        private readonly UiPresetRepository         $uiPresetRepository,
        private readonly StylePresetRepository      $stylePresetRepository,
        private readonly TitleTagConfigurationTransfer $titleTagConfigurationTransfer,
        private readonly SettingsStoreReader        $settingsStoreReader,
        private readonly PresetSelectionSettings    $presetSelectionSettings,
        private readonly ConfigBundleSection        $configBundleSection,
        private readonly ResultHandler              $resultHandler,
        private readonly LoggerInterface            $logger,
        private readonly AutomaticScheduleInterval $automaticInterval,
        private readonly LibraryMediaServersMigration $libraryMediaServersMigration,
        private readonly TriggerRepository          $triggerRepository,
        private readonly TaskRegistry               $taskRegistry,
        private readonly NotificationTargetBundleSection $notificationTargets,
        private readonly SecretsBundleSection       $secrets,
        private readonly MachineBundleSection       $machine,
        private readonly SettingsBundleCipher       $cipher,
        private readonly ScheduleClock              $scheduleClock,
        private readonly Config                     $config,
        private readonly PresetFileReader           $presetFileReader,
        private readonly ReferenceDirectory         $references,
        private readonly TaskOptionReferences       $optionReferences,
        private readonly ScanOwedMergeRepository $scanOwedMerges,
    ) {}

    /**
     * Normalize a caller-supplied group list to known groups, falling back to
     * {@see defaultGroups()} when nothing recognizable is named.
     *
     * @param list<string> $requested
     * @return list<string>
     */
    public static function normalizeGroups(array $requested): array
    {
        $groups = [];
        foreach (self::GROUPS as $group) {
            if (in_array($group, $requested, true)) {
                $groups[] = $group;
            }
        }

        return $groups === [] ? self::defaultGroups() : $groups;
    }

    /**
     * Build the bundle for the named groups.
     *
     * @param list<string> $groups
     * @return Result<array<string, mixed>>
     */
    public function exportBundle(array $groups): Result
    {
        $groups = self::normalizeGroups($groups);

        $bundle = [
            'version'     => self::BUNDLE_VERSION,
            'exported_at' => gmdate(DATE_ATOM),
            'groups'      => $groups,
        ];

        if (in_array(self::GROUP_SETTINGS, $groups, true)) {
            $settings = $this->exportSettings();
            if ($settings->isFailure()) {
                return $settings;
            }
            $bundle[self::GROUP_SETTINGS] = $settings->getValue();
        }

        if (in_array(self::GROUP_PATHS, $groups, true)) {
            $paths = $this->exportPaths();
            if ($paths->isFailure()) {
                return $paths;
            }
            $bundle[self::GROUP_PATHS] = $paths->getValue();
        }

        if (in_array(self::GROUP_TASK_PRESETS, $groups, true)) {
            $presets = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
            if ($presets->isFailure()) {
                return Result::databaseFailure('Task presets could not be read: ' . ReaderMessage::of($presets))->withFailureReason(MessageAudience::Reader)->withCause($presets)->withCategory(LogCategory::forClass(self::class));
            }
            $index = $this->references->index()->log($this->resultHandler, __METHOD__);
            if ($index->isFailure()) {
                return $index;
            }
            $rows = [];
            /** @var TaskPreset $preset */
            foreach ($presets->getValue() as $preset) {
                // The receiving app writes its own built-ins.
                if ($preset->isBuiltIn()) {
                    continue;
                }
                $rows[] = [
                    'uid'         => $preset->uid,
                    'preset_name' => $preset->presetName,
                    'task_key'     => $preset->taskKey,
                    'description' => $preset->description,
                    ...self::generatedNameFields($preset->generatedName),
                ] + $this->optionReferences->export($preset->taskKey, $preset->options, $index->getValue())
                    // The repository read the options as this version names them.
                    + ['options_version' => TaskOptionHistory::VERSION];
            }
            $bundle[self::GROUP_TASK_PRESETS] = $rows;
            $bundle[self::WRITTEN_DESCRIPTIONS] = true;
        }

        if (in_array(self::GROUP_SCHEDULES, $groups, true)) {
            $schedules = $this->exportSchedules();
            if ($schedules->isFailure()) {
                return $schedules;
            }
            $bundle[self::GROUP_SCHEDULES] = $schedules->getValue();
        }

        if (in_array(self::GROUP_TRIGGERS, $groups, true)) {
            $triggers = $this->exportTriggers();
            if ($triggers->isFailure()) {
                return $triggers;
            }
            $bundle[self::GROUP_TRIGGERS] = $triggers->getValue();
        }

        if (in_array(self::GROUP_NOTIFICATIONS, $groups, true)) {
            $targets = $this->notificationTargets->export();
            if ($targets->isFailure()) {
                return $targets;
            }
            $bundle[self::GROUP_NOTIFICATIONS] = $targets->getValue();
        }

        if (in_array(self::GROUP_UI_PRESETS, $groups, true)) {
            $uiPresets = $this->uiPresetRepository->exportUserPresets()->log($this->resultHandler, __METHOD__);
            if ($uiPresets->isFailure()) {
                return Result::databaseFailure('UI presets could not be read: ' . ReaderMessage::of($uiPresets))->withFailureReason(MessageAudience::Reader)->withCause($uiPresets)->withCategory(LogCategory::forClass(self::class));
            }
            $index = $this->references->index()->log($this->resultHandler, __METHOD__);
            if ($index->isFailure()) {
                return $index;
            }
            $rows = [];
            /** @var UiPreset $preset */
            foreach ($uiPresets->getValue() as $preset) {
                $row = [
                    'type'   => $preset->type,
                    'uid'    => $preset->uid,
                    'name'   => $preset->name,
                    'config' => LibraryRuleReferences::exportConfig($preset->type, $preset->config, $index->getValue(), false),
                ];
                if ($preset->description !== '') {
                    $row['description'] = $preset->description;
                }
                if (in_array($preset->type, UiPresetRepository::HIDEABLE_TYPES, true)) {
                    $row['version'] = PresetFile::head($preset->type)['version'];
                    $row['hidden'] = $preset->isHidden;
                    if ($preset->source !== null) {
                        $row[PresetSource::KEY] = $preset->source->said();
                    }
                }
                $rows[] = $row;
            }
            $bundle[self::GROUP_UI_PRESETS] = $rows;
        }

        if (in_array(self::GROUP_TAGS, $groups, true)) {
            $tags = $this->titleTagConfigurationTransfer->export()->log($this->resultHandler, __METHOD__);
            if ($tags->isFailure()) {
                return Result::databaseFailure('Title tag configuration could not be read: ' . ReaderMessage::of($tags))->withFailureReason(MessageAudience::Reader)->withCause($tags)->withCategory(LogCategory::forClass(self::class));
            }
            /** @var array<string, mixed> $tagPayload */
            $tagPayload = $tags->getValue();
            $bundle[self::GROUP_TAGS] = $tagPayload;
        }

        if (in_array(self::GROUP_CONFIG, $groups, true)) {
            $configSection = $this->configBundleSection->export()->log($this->resultHandler, __METHOD__);
            if ($configSection->isFailure()) {
                return $configSection;
            }
            $bundle[self::GROUP_CONFIG] = $configSection->getValue();
        }

        /** @var Result<array<string, mixed>> $result */
        $result = Result::successWithArray($bundle, 'Bundle exported (' . implode(', ', $groups) . ').', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Whether importing this payload with these groups may apply Secrets or This Machine's
     * Settings, which only an encrypted file carries. It is answered before the file is
     * opened, so an empty group list counts as every group.
     *
     * @param array<string, mixed> $payload
     * @param list<string> $groups
     */
    public static function mayApplySealedGroups(array $payload, array $groups): bool
    {
        $payload = self::withoutEnvelope($payload);
        if (!SettingsBundleCipher::isSealed($payload)) {
            return false;
        }

        return $groups === [] || array_intersect(self::SEALED_GROUPS, $groups) !== [];
    }

    /**
     * The sealed file for moving to a new installation: the named groups plus the sealed
     * ones, encrypted with `$password`. Naming no sealed group is refused, because that file
     * is a plain bundle and belongs to {@see exportBundle()}.
     *
     * @param list<string> $groups
     * @param list<string> $sealedGroups
     * @return Result<array<string, mixed>>
     */
    public function exportSealedBundle(array $groups, array $sealedGroups, #[\SensitiveParameter] string $password): Result
    {
        $sealed = array_values(array_intersect(self::SEALED_GROUPS, $sealedGroups));
        if ($sealed === []) {
            return Result::invalidArgumentFailure("Choose Secrets or This Machine's Settings to export an encrypted file.", LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $plain = array_values(array_intersect(self::GROUPS, $groups));
        $bundle = ['version' => self::BUNDLE_VERSION, 'exported_at' => gmdate(DATE_ATOM), 'groups' => []];
        if ($plain !== []) {
            $exported = $this->exportBundle($plain);
            if ($exported->isFailure()) {
                return $exported;
            }
            $bundle = $exported->getValue();
        }
        $bundle['groups'] = [...$plain, ...$sealed];

        foreach ($sealed as $group) {
            $section = ($group === self::GROUP_SECRETS ? $this->secrets->export() : $this->machine->export())->log($this->resultHandler, __METHOD__);
            if ($section->isFailure()) {
                return $section;
            }
            $bundle[$group] = $section->getValue();
        }

        $json = Json::encodeDisplayValue($bundle);
        if ($json === null) {
            return Result::invalidJsonFailure('The settings file could not be written as JSON.')->withCategory(LogCategory::forClass(self::class));
        }

        return $this->cipher->seal($json, $password, self::SEALED_VERSION)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Apply a bundle. Unknown groups in the payload are ignored; a group the payload does not
     * carry is left untouched locally.
     *
     * @param array<string, mixed> $payload
     * @param list<string> $groups Restrict the import to these groups. Empty means every
     *        group the payload carries, which is what the JSON API and any bookmarked post
     *        get by saying nothing. A group named here that the payload does not carry is
     *        not there to import, and a group the payload carries and this list omits is
     *        left alone, which is what the parameter is for.
     * @param string $password Opens a sealed file. A plain file ignores it.
     * @param (\Closure(string, string, string, string): ?string)|null $importerRefusal Why sign-in
     *        and network rules would refuse the device doing the import, as
     *        {@see MachineBundleSection::import()} asks it. The file's rules stay local when it
     *        gives a reason.
     * @param bool $overPlainHttp The import arrived unencrypted, so Network Access Anywhere stays local.
     * @return Result<BundleSummary>
     */
    public function importBundle(array $payload, array $groups = [], #[\SensitiveParameter] string $password = '', ?\Closure $importerRefusal = null, bool $overPlainHttp = false): Result
    {
        // Tolerate the {ok, data} API envelope: a file the API served and a user saved is
        // still a bundle, and refusing it would make a downloadable export un-importable.
        $payload = self::withoutEnvelope($payload);

        $isSealed = SettingsBundleCipher::isSealed($payload);
        if ($isSealed) {
            $opened = $this->openSealed($payload, $password);
            if ($opened->isFailure()) {
                return $opened;
            }
            $payload = $opened->getValue();
        }

        $version = Cast::toInt($payload['version'] ?? 1);
        if ($version > self::BUNDLE_VERSION) {
            return Result::invalidArgumentFailure(
                'This file was written by a newer version of Tabularr. Upgrade before importing it.',
                LogLevel::Notice,
            );
        }
        $payload = self::withPathsGroup(self::withListSections($payload), $version);

        $summary = [
            'settings'     => 0,
            'paths'        => 0,
            'task_presets' => 0,
            'schedules'    => 0,
            'triggers'     => 0,
            // Each trigger that answers at another number than the file gave it, so the
            // report names the webhook URL to change in the app that calls it.
            'trigger_urls' => [],
            // Each schedule, trigger, and tag rule a plain file left off, so the report names what to
            // check and switch on.
            'switched_off' => [],
            'notifications' => 0,
            'ui_presets'   => 0,
            // Each saved preset here that a preset of the file replaced, because it had the same
            // name, so the report names what the import wrote over.
            'replaced_presets' => [],
            'tags'         => '',
            'config'       => [
                'libraries'     => 0,
                'connections'   => 0,
                'global'        => 0,
                // Structured rather than folded into `skipped`: the post-import report lists
                // every one of them, and an import that seeds an unmounted machine can easily
                // carry twenty. A sentence would have to truncate; a list does not.
                'missing_paths' => [],
                'keys_needed'   => [],
            ],
            'sealed'       => $isSealed,
            'secrets'      => 0,
            'machine'      => 0,
            'skipped'      => [],
        ];

        // Everything the caller asked for that this payload actually has, resolved once and
        // consulted per group below. Computed against the payload rather than taken at face
        // value so the "left out" note names only groups the user could really have had.
        $wanted = self::wantedGroups($groups, $isSealed);
        $omitted = self::omittedGroups($payload, $wanted, $version, $isSealed);
        if (!$isSealed && array_filter(self::SEALED_GROUPS, static fn(string $group): bool => self::nonEmptyArray($payload[$group] ?? null)) !== []) {
            $summary['skipped'][] = 'This file carries secrets or machine settings without encryption, so they were not applied.';
        }
        if ($omitted !== []) {
            // This is said out loud, because a partial import reporting "Imported 4
            // settings." looks like a bundle that held 4 things.
            $summary['skipped'][] = 'Left out at your request: ' . implode(', ', $omitted) . '.';
        }

        $group = '';
        $switchedOff = new ImportSwitchedOff();
        $applied = $this->applyGroups($payload, $version, $wanted, $isSealed, $summary, $group, $switchedOff, $importerRefusal, $overPlainHttp);
        $summary['switched_off'] = $switchedOff->rows();
        if ($applied->isFailure()) {
            return self::stoppedIn($group, $applied, $summary);
        }

        /** @var Result<BundleSummary> $result */
        $result = Result::successWithArray($summary, self::describeSummary($summary), LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Applies each wanted group in turn and stops at the first that fails. `$summary` then
     * holds what the groups before it applied, and `$group` names the one that failed.
     *
     * @param array<string, mixed> $payload
     * @param array<string, true> $wanted
     * @param BundleSummary $summary
     * @param-out BundleSummary $summary
     * @param (\Closure(string, string, string, string): ?string)|null $importerRefusal
     * @return Result<null>
     */
    private function applyGroups(array $payload, int $version, array $wanted, bool $isSealed, array &$summary, string &$group, ImportSwitchedOff $switchedOff, ?\Closure $importerRefusal, bool $overPlainHttp): Result
    {
        // config.json comes first, because libraries and connections are what the
        // database-backed groups below are configured against, and a library row has to
        // exist before a setting that names one means anything.
        if (isset($wanted[self::GROUP_CONFIG]) && is_array($payload[self::GROUP_CONFIG] ?? null)) {
            $group = self::GROUP_CONFIG;
            /** @var array<string, mixed> $configSection */
            $configSection = $payload[self::GROUP_CONFIG];
            // An import restarts nothing, so the boot migration never sees a bundle from
            // before `media_servers`. Its paths are migrated here, before the library save
            // writes the key on every path. The bundle's connections are named too, because
            // the import adds them before the libraries.
            if (is_array($configSection['libraries'] ?? null)) {
                $bundleConnections = is_array($configSection['connections'] ?? null) ? $configSection['connections'] : [];
                $migrated = $this->libraryMediaServersMigration->migrateBundleLibraries($configSection['libraries'], $bundleConnections)
                    ->log($this->resultHandler, __METHOD__);
                if ($migrated->isFailure()) {
                    return $migrated;
                }
                $configSection['libraries'] = $migrated->getValue();
            }
            $config = $this->configBundleSection->import($configSection, $summary['skipped'], $summary['config'])
                ->log($this->resultHandler, __METHOD__);
            if ($config->isFailure()) {
                return $config;
            }
            $summary['config'] = $config->getValue();
        }

        // Preset selections are collected here and written after the ui_presets group below,
        // because they name presets and a name resolves only once its row exists.
        /** @var array<string, list<string>> $deferredSelections */
        $deferredSelections = [];

        if (isset($wanted[self::GROUP_SETTINGS]) && is_array($payload[self::GROUP_SETTINGS] ?? null)) {
            $group = self::GROUP_SETTINGS;
            $settings = $this->importSettings($payload[self::GROUP_SETTINGS], $version, $summary['skipped'], $deferredSelections);
            if ($settings->isFailure()) {
                return $settings;
            }
            $summary['settings'] = $settings->getValue();
        }

        if (isset($wanted[self::GROUP_PATHS]) && is_array($payload[self::GROUP_PATHS] ?? null)) {
            $group = self::GROUP_PATHS;
            /** @var array<string, mixed> $pathsSection */
            $pathsSection = $payload[self::GROUP_PATHS];
            $paths = $this->importPaths($pathsSection);
            if ($paths->isFailure()) {
                return $paths;
            }
            $summary['paths'] = $paths->getValue();
        }

        $leftOut = new LeftOutPresets();
        // The saved presets come before the task presets and the schedules, whose options name
        // rename presets.
        if (isset($wanted[self::GROUP_UI_PRESETS]) && is_array($payload[self::GROUP_UI_PRESETS] ?? null)) {
            $group = self::GROUP_UI_PRESETS;
            $uiPresets = $this->importUiPresets($payload[self::GROUP_UI_PRESETS], $version, $leftOut, $summary['skipped'], $summary['replaced_presets']);
            if ($uiPresets->isFailure()) {
                return $uiPresets;
            }
            $summary['ui_presets'] = $uiPresets->getValue();
        }

        if ($deferredSelections !== []) {
            $group = self::GROUP_SETTINGS;
            $applied = $this->applyPresetSelections($deferredSelections, self::namesLockedStylePreset($payload), $summary['skipped']);
            if ($applied->isFailure()) {
                return $applied;
            }
            $summary['settings'] += $applied->getValue();
        }

        // A version 1 bundle spells the task presets `presets` from the JSON API or
        // `schedules` from the HTMX partial, which are the two halves of the format that
        // drifted apart. Version 2 uses `schedules` for schedules, so the alias is read
        // only for older files.
        $taskPresetRows = self::taskPresetRows($payload, $version);
        if (is_array($taskPresetRows) && $version < self::TASK_KEYS_VERSION) {
            $taskPresetRows = self::withTaskKeys($taskPresetRows, 'Task preset', 'preset_name', $summary['skipped']);
        }
        if (is_array($taskPresetRows) && $version < self::ASK_CONNECTIONS_VERSION) {
            $taskPresetRows = self::withJoinedTasks($taskPresetRows);
        }
        if (is_array($taskPresetRows) && $version < self::OPTION_KEYS_VERSION) {
            $taskPresetRows = self::withOptionKeys($taskPresetRows);
        }
        if (is_array($taskPresetRows) && $version < self::TASK_DEFAULTS_VERSION) {
            $taskPresetRows = self::withOldTaskDefaults($taskPresetRows);
        }
        if (is_array($taskPresetRows) && $version < self::LOG_FILE_VERSION) {
            $taskPresetRows = self::withLogFiles($taskPresetRows);
        }
        if (is_array($taskPresetRows)) {
            $taskPresetRows = self::withoutWordCounts($taskPresetRows);
        }
        if (is_array($taskPresetRows) && ($payload[self::WRITTEN_DESCRIPTIONS] ?? false) !== true) {
            $taskPresetRows = self::withoutCopiedDescriptions($taskPresetRows);
        }
        // A file written before Add Locking Tags became two tasks is split as schema step 254
        // split the stored rows, and its schedules and triggers read their presets in the index.
        $tagSplit = V254TaskCatalogNames::splitFilePresets(is_array($taskPresetRows) ? array_values($taskPresetRows) : []);
        if (is_array($taskPresetRows)) {
            $taskPresetRows = $tagSplit['rows'];
        }
        $tagRowsOff = [ImportSwitchedOff::SCHEDULE => [], ImportSwitchedOff::TRIGGER => []];
        if (isset($wanted[self::GROUP_TASK_PRESETS]) && is_array($taskPresetRows)) {
            $group = self::GROUP_TASK_PRESETS;
            array_push($summary['skipped'], ...$tagSplit['notes']);
            $resolved = $this->withLocalOptions(array_values($taskPresetRows), $version, $leftOut, $summary['skipped']);
            if ($resolved->isFailure()) {
                return $resolved;
            }
            $taskPresetRows = $resolved->getValue();
            if (!$isSealed) {
                $off = $this->switchOffUsersOfChangedPresets($taskPresetRows, $switchedOff);
                if ($off->isFailure()) {
                    return $off;
                }
            }
            $refused = [];
            $imported = $this->taskPresetRepository->importPresets($taskPresetRows, $summary['skipped'], $refused, $summary['replaced_presets'])->log($this->resultHandler, __METHOD__);
            if ($imported->isFailure()) {
                return Result::databaseFailure('Task preset import failed: ' . ReaderMessage::of($imported))->withFailureReason(MessageAudience::Reader)->withCause($imported)->withCategory(LogCategory::forClass(self::class));
            }
            foreach ($refused as $preset) {
                $leftOut->addTaskPreset($preset['uid'], $preset['task_key'], $preset['preset_name']);
            }
            $summary['task_presets'] = $imported->getValue();
        }

        // Only a version 2+ bundle carries real schedules under this key.
        if (isset($wanted[self::GROUP_SCHEDULES])
            && $version >= self::SCHEDULES_VERSION
            && is_array($payload[self::GROUP_SCHEDULES] ?? null)) {
            $group = self::GROUP_SCHEDULES;
            $scheduleRows = $payload[self::GROUP_SCHEDULES];
            if ($version < self::TASK_KEYS_VERSION) {
                $scheduleRows = self::withTaskKeys($scheduleRows, 'Schedule', 'schedule_name', $summary['skipped']);
            }
            if ($version < self::ASK_CONNECTIONS_VERSION) {
                $scheduleRows = self::withJoinedTasks($scheduleRows);
            }
            if ($version < self::OPTION_KEYS_VERSION) {
                $scheduleRows = self::withOptionKeys($scheduleRows);
            }
            if ($version < self::LOG_FILE_VERSION) {
                $scheduleRows = self::withLogFiles($scheduleRows);
            }
            $scheduleRows = self::withoutWordCounts($scheduleRows);
            $scheduleSplit = V254TaskCatalogNames::splitFileRows(array_values($scheduleRows), 'schedule_name', $version >= self::PRESET_UIDS_VERSION, $tagSplit['index'], false);
            $scheduleRows = $scheduleSplit['rows'];
            array_push($summary['skipped'], ...$scheduleSplit['notes']);
            $tagRowsOff[ImportSwitchedOff::SCHEDULE] = $scheduleSplit['off'];
            $schedules = $this->importSchedules($scheduleRows, $version, $isSealed, $leftOut, $switchedOff, $summary['skipped']);
            if ($schedules->isFailure()) {
                return $schedules;
            }
            $summary['schedules'] = $schedules->getValue();
        }

        // Triggers follow the task presets, because each one names its presets.
        if (isset($wanted[self::GROUP_TRIGGERS])
            && $version >= self::TRIGGERS_VERSION
            && is_array($payload[self::GROUP_TRIGGERS] ?? null)) {
            $group = self::GROUP_TRIGGERS;
            $triggerRows = $version < self::ASK_CONNECTIONS_VERSION ? self::withJoinedTasks($payload[self::GROUP_TRIGGERS]) : $payload[self::GROUP_TRIGGERS];
            $triggerSplit = V254TaskCatalogNames::splitFileRows(array_values($triggerRows), 'name', $version >= self::PRESET_UIDS_VERSION, $tagSplit['index'], true);
            array_push($summary['skipped'], ...$triggerSplit['notes']);
            $tagRowsOff[ImportSwitchedOff::TRIGGER] = $triggerSplit['off'];
            $triggers = $this->importTriggers(self::withCurrentTaskNames($triggerSplit['rows']), $version >= self::PRESET_UIDS_VERSION, $version < self::TASK_DEFAULTS_VERSION, $isSealed, $leftOut, $switchedOff, $summary['skipped'], $summary['trigger_urls']);
            if ($triggers->isFailure()) {
                return $triggers;
            }
            $summary['triggers'] = $triggers->getValue();
        }

        $tagsOff = $this->turnOffTagRowsThatWouldAddGroups(isset($wanted[self::GROUP_TASK_PRESETS]) ? $tagSplit['index'] : [], $tagRowsOff, $switchedOff);
        if ($tagsOff->isFailure()) {
            return $tagsOff;
        }

        // Notification targets follow the config, because their conditions name libraries.
        if (isset($wanted[self::GROUP_NOTIFICATIONS])
            && $version >= self::NOTIFICATIONS_VERSION
            && is_array($payload[self::GROUP_NOTIFICATIONS] ?? null)) {
            $group = self::GROUP_NOTIFICATIONS;
            $targets = $this->notificationTargets->import($payload[self::GROUP_NOTIFICATIONS], $summary['skipped'], $version >= self::MESSAGE_CHOICES_VERSION);

            if ($targets->isFailure()) {
                return $targets;
            }
            $summary['notifications'] = $targets->getValue();
        }

        if (isset($wanted[self::GROUP_TAGS]) && is_array($payload[self::GROUP_TAGS] ?? null)) {
            /** @var array<string, mixed> $tagPayload */
            $tagPayload = $payload[self::GROUP_TAGS];
            $tagsOff = new TitleTagImportSwitchedOff();
            $tags = $this->titleTagConfigurationTransfer->import($tagPayload, $isSealed, $tagsOff)->log($this->resultHandler, __METHOD__);
            foreach ($tagsOff->rules() as $ruleId => $ruleName) {
                $switchedOff->add(ImportSwitchedOff::TAG_RULE, $ruleId, $ruleName, ImportSwitchedOff::REASON_NEW);
            }
            foreach (array_keys($tagsOff->ownSchedules()) as $connectionId) {
                $own = $this->scheduleRepository->getBySystemKey(TitleTagSyncSchedules::keyFor($connectionId))->log($this->resultHandler, __METHOD__);
                if ($own->isSuccess()) {
                    self::noteSchedule($switchedOff, $own->getValue()->id, $own->getValue()->scheduleName, true, null);
                }
            }
            if ($tags->isFailure()) {
                // A tag payload this app cannot read must not discard the groups already
                // applied, so it is reported alongside them.
                $summary['skipped'][] = 'Title tags: ' . ReaderMessage::of($tags);
            } else {
                $summary['tags'] = ReaderMessage::of($tags);
            }
        }

        // Secrets follow every group they attach to, and the machine's sign-in rules follow
        // the account the secrets carry.
        if ($isSealed && isset($wanted[self::GROUP_SECRETS]) && is_array($payload[self::GROUP_SECRETS] ?? null)) {
            $group = self::GROUP_SECRETS;
            /** @var array<string, mixed> $secretsSection */
            $secretsSection = $payload[self::GROUP_SECRETS];
            $secrets = $this->secrets->import($secretsSection, $summary['skipped'])->log($this->resultHandler, __METHOD__);
            if ($secrets->isFailure()) {
                return $secrets;
            }
            $applied = $secrets->getValue();
            $summary['secrets'] = $applied['connections'] + $applied['notifications'] + $applied['account'] + $applied['api_tokens'] + $applied['triggers'];
            $summary['config']['keys_needed'] = array_values(array_diff($summary['config']['keys_needed'], $applied['keyed']));
        }
        if ($isSealed && isset($wanted[self::GROUP_MACHINE]) && is_array($payload[self::GROUP_MACHINE] ?? null)) {
            $group = self::GROUP_MACHINE;
            /** @var array<string, mixed> $machineSection */
            $machineSection = $payload[self::GROUP_MACHINE];
            $machine = $this->machine->import($machineSection, $summary['skipped'], $importerRefusal, $overPlainHttp)->log($this->resultHandler, __METHOD__);
            if ($machine->isFailure()) {
                return $machine;
            }
            $summary['machine'] = $machine->getValue();
        }

        return Result::success();
    }

    /**
     * Writes a file's saved presets and counts them. A preset with the name of one here replaces
     * it, which is what a restore needs, and each one replaced is named in `$replaced`.
     *
     * @param array<mixed> $rows
     * @param list<string> $skipped
     * @param list<string> $replaced
     * @param-out list<string> $replaced
     * @return Result<int>
     */
    private function importUiPresets(array $rows, int $version, LeftOutPresets $leftOut, array &$skipped, array &$replaced): Result
    {
        /** @var array<int, mixed> $uiRows */
        $uiRows = $rows;
        if ($version < self::FILTER_PRESET_OBJECT_VERSION) {
            $uiRows = self::withFilterPresetObjects($uiRows);
        }
        if ($version < self::SAME_TRACK_VERSION) {
            $uiRows = self::withSameTrackRules($uiRows);
        }
        if ($version < self::STYLE_COLUMNS_VERSION) {
            $uiRows = self::withStyleColumns($uiRows);
        }
        if ($version < self::TRACK_COUNTS_VERSION) {
            $uiRows = self::withTrackCountZeros($uiRows);
        }
        $index = $this->references->index()->log($this->resultHandler, __METHOD__);
        if ($index->isFailure()) {
            return $index;
        }
        $uiRows = self::withLocalLibraries($this->withPresentShapes($uiRows, $skipped), $index->getValue(), $skipped);
        $refused = [];
        $imported = $this->uiPresetRepository->importUserPresets($uiRows, $skipped, $refused, $replaced)->log($this->resultHandler, __METHOD__);
        if ($imported->isFailure()) {
            return Result::databaseFailure('UI preset import failed: ' . ReaderMessage::of($imported))->withFailureReason(MessageAudience::Reader)->withCause($imported)->withCategory(LogCategory::forClass(self::class));
        }

        foreach ($refused[UiPresetRepository::TYPE_RENAME] ?? [] as $name) {
            $leftOut->addRenamePreset($name);
        }

        // Settings bundles write straight through UiPresetRepository so every
        // preset type gets its normal validation. Style presets normally go through
        // StylePresetRepository, which also invalidates its cross-worker cache.
        // Without doing that here, the settings page sees the imported rows directly
        // while /media can keep serving the styles that were cached before import.
        if (self::containsStylePreset($uiRows) && $imported->getValue() > 0) {
            $this->stylePresetRepository->bumpCache();
        }

        return $imported;
    }

    /**
     * The saved preset rows with the ids here of the libraries their rules name. A filter that
     * names one that is not here is left out, and so is a style, and each is named.
     *
     * @param array<int, mixed> $rows
     * @param list<string> $skipped
     * @param-out list<string> $skipped
     * @return array<int, mixed>
     */
    private static function withLocalLibraries(array $rows, ReferenceIndex $index, array &$skipped): array
    {
        foreach ($rows as $position => $row) {
            if (!is_array($row) || !is_array($row['config'] ?? null)) {
                continue;
            }
            $type = Cast::toString($row['type'] ?? '');
            $label = ucfirst($type) . ' preset ' . PresetNote::quote(Cast::toString($row['name'] ?? ''));
            ['config' => $row['config'], 'notes' => $notes, 'problem' => $problem] = LibraryRuleReferences::readConfig($type, $row['config'], $index, true);
            if ($problem !== null) {
                $skipped[] = $label . ' was left out. ' . $problem;
                unset($rows[$position]);
                continue;
            }
            if ($notes !== []) {
                $skipped[] = $label . ' was changed. ' . implode(' ', PresetNote::sentences($notes));
            }
            $rows[$position] = $row;
        }

        return $rows;
    }

    /**
     * The task preset rows with the ids here of what their options name. A row whose options cannot
     * be used is left out, named, and noted in `$leftOut`, because a preset without the option runs
     * over more.
     *
     * @param list<mixed> $rows
     * @param list<string> $skipped
     * @return Result<list<mixed>>
     */
    private function withLocalOptions(array $rows, int $version, LeftOutPresets $leftOut, array &$skipped): Result
    {
        $index = $this->optionIndex($leftOut);
        if ($index->isFailure()) {
            return $index;
        }
        $kept = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim(Cast::toString($row['preset_name'] ?? ''));
            $taskKey = trim(Cast::toString($row['task_key'] ?? ''));
            $read = $this->localOptions($taskKey, $row['options'] ?? $row['config'] ?? [], $row, $version, $index->getValue());
            if ($read->refusal !== '') {
                $leftOut->addTaskPreset(trim(Cast::toString($row['uid'] ?? '')), $taskKey, $name);
                $skipped[] = 'Task preset "' . $name . '" was left out. ' . $read->refusal;
                continue;
            }
            if ($read->leftOut !== []) {
                $skipped[] = 'Task preset "' . $name . '" was changed. ' . implode(' ', $read->leftOut);
            }
            $row['options'] = $read->options;
            $kept[] = $row;
        }

        return Result::successWithArray($kept, 'Task preset options read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What an option of the file can name here. A rename preset the file held and the import left
     * out is not among them, because one of that name that was here before renames another way.
     *
     * @return Result<ReferenceIndex>
     */
    private function optionIndex(LeftOutPresets $leftOut): Result
    {
        $index = $this->references->index()->log($this->resultHandler, __METHOD__);

        return $index->isFailure() ? $index : Result::successWithObject(
            $index->getValue()->withLeftOut(RowReference::RenamePreset, $leftOut->renamePresets()),
            'References of task options indexed.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The options of a task preset or schedule row, as {@see TaskOptionReferences} reads them here.
     * Options that cannot be read are refused, because the task runs on its defaults without them.
     *
     * @param array<array-key, mixed> $row
     */
    private function localOptions(string $taskKey, mixed $options, array $row, int $version, ReferenceIndex $index): TaskOptionReferencesRead
    {
        if (!is_array($options) || ($options !== [] && array_is_list($options))) {
            return TaskOptionReferencesRead::refused('Its options cannot be read.');
        }

        return $this->optionReferences->import(
            $taskKey,
            Cast::toStringKeyedArray($options),
            $row[TaskOptionReferences::KEY] ?? null,
            $index,
            $version >= self::NAMED_ROWS_VERSION,
        );
    }

    /**
     * The failure of an import that stopped in `$group`. The groups before it stay applied, and
     * its own rows before the failing one do too, so the message says both, and it names what
     * the import left off.
     *
     * @param Result<null> $failure
     * @param BundleSummary $summary
     * @return Result<BundleSummary>
     */
    private static function stoppedIn(string $group, Result $failure, array $summary): Result
    {
        $landed = self::landedParts($summary);
        $off = array_map(static fn(array $row): string => '"' . $row['name'] . '"', $summary['switched_off']);

        return Result::runtimeFailure(
            rtrim(ReaderMessage::of($failure), '. ') . '. '
            . ($landed === [] ? 'Nothing was applied before that.' : 'Applied before that: ' . ListWords::joined($landed) . '.')
            . ' ' . self::groupLabel($group) . ' may be applied in part, and nothing after it was.'
            . ($off === [] ? '' : ' Switched off here: ' . ListWords::joined($off) . '.'),
            $failure->getLogLevel(),
        )->withCause($failure)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The bundle inside a sealed file. Its sealed groups apply only because the password
     * opened it.
     *
     * @param array<string, mixed> $payload
     * @return Result<array<string, mixed>>
     */
    private function openSealed(array $payload, #[\SensitiveParameter] string $password): Result
    {
        if (Cast::toInt($payload['version'] ?? 0) > self::SEALED_VERSION) {
            return Result::invalidArgumentFailure(
                'This file was written by a newer version of Tabularr. Upgrade before importing it.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }
        $opened = $this->cipher->open($payload, $password)->log($this->resultHandler, __METHOD__);
        if ($opened->isFailure()) {
            return $opened;
        }
        // The opened part is request input of its own, so it is decoded as the open part was, and
        // a text with a NUL byte inside it is left out, as docs/PATHS.md "Names with a NUL byte" says.
        $inner = RequestJson::decodeValue($opened->getValue(), $jsonError);
        if (!is_array($inner) || SettingsBundleCipher::isSealed($inner)) {
            return Result::invalidJsonFailure('The encrypted file holds no settings.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<array<string, mixed>> $result */
        $result = Result::successWithArray(Cast::toStringKeyedArray($inner), 'Encrypted settings file opened.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * How much of each part a sealed file carries, once its password opens it. The import
     * dialog's picker shows these counts as it shows a plain file's, and nothing else from
     * inside the file leaves the server. A wrong password or a changed file is the refusal
     * the import itself gives.
     *
     * @param array<string, mixed> $payload
     * @return Result<array<string, mixed>> group to its count, or to its counts by kind for
     *         `config` and `secrets`, and `true` for `tags`. A group the file does not carry
     *         is absent, as {@see payloadCarries()} answers.
     */
    public function sealedContents(array $payload, #[\SensitiveParameter] string $password): Result
    {
        $payload = self::withoutEnvelope($payload);
        if (!SettingsBundleCipher::isSealed($payload)) {
            return Result::invalidArgumentFailure('This file is not encrypted.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $opened = $this->openSealed($payload, $password);
        if ($opened->isFailure()) {
            return $opened;
        }
        $inner = $opened->getValue();
        $version = Cast::toInt($inner['version'] ?? 1);
        if ($version > self::BUNDLE_VERSION) {
            return Result::invalidArgumentFailure(
                'This file was written by a newer version of Tabularr. Upgrade before importing it.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<array<string, mixed>> $result */
        $result = Result::successWithArray(self::contentCounts(self::withPathsGroup(self::withListSections($inner), $version), $version), 'Encrypted settings file read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * The counts {@see sealedContents()} gives, in the shape `countBundle()` in
     * settings-bundle.js gives for a plain file, so one wording describes both.
     *
     * @param array<string, mixed> $payload a bundle with its paths already in the `paths` group
     * @return array<string, mixed>
     */
    private static function contentCounts(array $payload, int $version): array
    {
        $counts = [];
        foreach ([...self::GROUPS, ...self::SEALED_GROUPS] as $group) {
            if (!self::payloadCarries($payload, $group, $version)) {
                continue;
            }
            $section = $payload[$group] ?? null;
            $counts[$group] = match ($group) {
                self::GROUP_PATHS        => array_sum(array_map(
                    static fn(mixed $list): int => is_array($list) ? count($list) : 0,
                    is_array($section) ? array_values($section) : [],
                )),
                self::GROUP_TASK_PRESETS => count(self::taskPresetRows($payload, $version) ?? []),
                self::GROUP_TAGS         => true,
                self::GROUP_CONFIG       => [
                    'libraries'   => self::listCount($section, 'libraries'),
                    'connections' => self::listCount($section, 'connections'),
                ],
                self::GROUP_SECRETS      => [
                    'connections'   => self::listCount($section, 'connections'),
                    'notifications' => self::listCount($section, 'notifications'),
                    'account'       => is_array($section) && is_array($section['account'] ?? null) ? 1 : 0,
                    'api_tokens'    => self::listCount($section, 'api_tokens'),
                    'triggers'      => self::listCount($section, 'triggers'),
                ],
                self::GROUP_MACHINE      => self::listCount($section, 'global'),
                default                  => is_array($section) ? count($section) : 0,
            };
        }

        return $counts;
    }

    /** How many entries a section's list holds, or 0 when the section or the list is missing. */
    private static function listCount(mixed $section, string $key): int
    {
        return is_array($section) && is_array($section[$key] ?? null) ? count($section[$key]) : 0;
    }

    /**
     * The groups an import will actually apply, as a lookup.
     *
     * An empty `$requested` means everything in the file. That is what keeps the JSON API,
     * a bookmarked `POST /partials/settings/import` and a browser with JavaScript off
     * importing the whole bundle. Only a caller that names groups gets a narrowed import.
     *
     * Unknown names are dropped rather than refused, because a bundle from a newer build
     * can carry a group this one cannot apply and a picker offering it sends it back here.
     * {@see GROUPS} is the vocabulary.
     *
     * A v1 file spells its task presets `schedules`, which does not need handling here: the
     * alias is read under {@see GROUP_TASK_PRESETS} and the schedules branch is guarded on
     * the version, so checking "Task presets" on such a file gets them and checking
     * "Schedules" correctly gets nothing.
     *
     * The sealed groups join only when the file was sealed.
     *
     * @param list<string> $requested
     * @return array<string, true>
     */
    private static function wantedGroups(array $requested, bool $isSealed): array
    {
        $wanted = [];
        foreach ($isSealed ? [...self::GROUPS, ...self::SEALED_GROUPS] : self::GROUPS as $group) {
            if ($requested === [] || in_array($group, $requested, true)) {
                $wanted[$group] = true;
            }
        }

        return $wanted;
    }

    /**
     * The groups this payload carries that the caller chose to leave out. The note is what
     * turns a narrowed import into a reported one.
     *
     * @param array<string, mixed> $payload
     * @param array<string, true> $wanted
     * @return list<string>
     */
    private static function omittedGroups(array $payload, array $wanted, int $version, bool $isSealed): array
    {
        $omitted = [];
        foreach ($isSealed ? [...self::GROUPS, ...self::SEALED_GROUPS] : self::GROUPS as $group) {
            if (isset($wanted[$group]) || !self::payloadCarries($payload, $group, $version)) {
                continue;
            }
            $omitted[] = self::groupLabel($group);
        }

        return $omitted;
    }

    /**
     * Whether a payload has something an import would actually apply for a group.
     *
     * Non-emptiness matters here and nowhere else. An import branch runs over an empty
     * group as a no-op, and this answers a different question: what did the user turn down?
     * A bundle whose `ui_presets` is `[]` offered nothing, so reporting "left out at your
     * request: Saved presets" describes a choice nobody made and a loss that did not
     * happen. The picker's first end-to-end run showed that.
     *
     * This is the rule the import dialog's own inventory applies before it offers a
     * checkbox, in `inspectBundle()` in settings-bundle.js. The two are written twice
     * because one runs in a browser and one does not. They must answer alike, and the tests
     * on both sides pin the awkward cases: a v1 file's `schedules`, and a `config` section
     * carrying only preferences.
     *
     * @param array<string, mixed> $payload
     */
    private static function payloadCarries(array $payload, string $group, int $version): bool
    {
        if ($group === self::GROUP_TASK_PRESETS) {
            return self::taskPresetRows($payload, $version) !== null
                && self::taskPresetRows($payload, $version) !== [];
        }
        if ($group === self::GROUP_PATHS) {
            $section = $payload[self::GROUP_PATHS] ?? null;
            return is_array($section) && array_filter($section, self::nonEmptyArray(...)) !== [];
        }
        if ($group === self::GROUP_SCHEDULES) {
            // In a v1 file this key holds task presets, so the file carries no schedules
            // however full it looks.
            return $version >= self::SCHEDULES_VERSION && self::nonEmptyArray($payload[self::GROUP_SCHEDULES] ?? null);
        }
        if ($group === self::GROUP_SECRETS) {
            // An export writes every list even when it is empty, so the section alone says
            // nothing about what it carries.
            $section = $payload[self::GROUP_SECRETS] ?? null;
            return is_array($section) && array_filter($section, self::nonEmptyArray(...)) !== [];
        }
        if ($group === self::GROUP_MACHINE) {
            return self::listCount($payload[self::GROUP_MACHINE] ?? null, 'global') > 0;
        }

        return self::nonEmptyArray($payload[$group] ?? null);
    }

    private static function nonEmptyArray(mixed $value): bool
    {
        return is_array($value) && $value !== [];
    }

    /**
     * The task-preset rows, wherever this bundle version keeps them.
     *
     * A version 1 bundle spells them `presets` from the JSON API or `schedules` from the
     * HTMX partial, which are the two halves of the format that drifted apart. Version 2
     * uses `schedules` for schedules, so the alias is read only for older files. There is
     * one reader, because the import branch and the probe of what a file carries must
     * agree.
     *
     * @param array<string, mixed> $payload
     * @return array<int|string, mixed>|null
     */
    private static function taskPresetRows(array $payload, int $version): ?array
    {
        $rows = $payload[self::GROUP_TASK_PRESETS] ?? null;
        if (!is_array($rows) && $version < self::SCHEDULES_VERSION) {
            $rows = $payload['presets'] ?? $payload[self::GROUP_SCHEDULES] ?? null;
        }

        return is_array($rows) ? $rows : null;
    }

    /**
     * The task preset rows of a bundle written before V155, each without the task
     * description it copied. An Edit Tracks preset keeps its own, which its recipe builder
     * wrote.
     *
     * @param array<int|string, mixed> $rows
     * @return array<int|string, mixed>
     */
    private static function withoutCopiedDescriptions(array $rows): array
    {
        foreach ($rows as $index => $row) {
            if (is_array($row) && ($row['task_key'] ?? null) !== V155TaskPresetBuiltIns::EDIT_TRACKS_KEY) {
                $row['description'] = '';
                $rows[$index] = $row;
            }
        }

        return $rows;
    }

    /**
     * The rows of a bundle written before tasks had keys, with each `task_id` replaced by the
     * task's `task_key` through the map the schema step froze. A row of a removed task is
     * left out and named in `$skipped`.
     *
     * @param array<int|string, mixed> $rows
     * @param list<string> $skipped
     * @return list<array<string, mixed>>
     */
    private static function withTaskKeys(array $rows, string $noun, string $nameField, array &$skipped): array
    {
        $converted = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $row = Cast::toStringKeyedArray($row);
            $id = trim(Cast::toString($row['task_id'] ?? ''));
            unset($row['task_id']);
            $key = $id === '' ? null : V133TaskKeys::keyFor($id);
            if ($id !== '' && $key === null) {
                $skipped[] = $noun . ' "' . Cast::toString($row[$nameField] ?? '') . '" was skipped, because its task does not exist in this version.';
                continue;
            }
            $row['task_key'] = $key ?? '';
            $converted[] = $row;
        }

        return $converted;
    }

    /**
     * The UI preset rows of a bundle written before a filter preset held its default Filter
     * context, with each filter preset's rule list moved under `rules` and Matching files as
     * its default, as schema step 136 rewrote the stored ones.
     *
     * @param array<int, mixed> $rows
     * @return array<int, mixed>
     */
    private static function withFilterPresetObjects(array $rows): array
    {
        foreach ($rows as $index => $row) {
            if (!is_array($row) || Cast::toString($row['type'] ?? '') !== 'filter') {
                continue;
            }
            $rules = $row['config'] ?? [];
            $row['config'] = [
                UiPreset::FILTER_RULES_KEY => is_array($rules) && array_is_list($rules) ? $rules : [],
                UiPreset::ADDITIONAL_FILES_KEY => AdditionalFiles::MatchingFiles->value,
            ];
            $rows[$index] = $row;
        }

        return $rows;
    }

    /**
     * The UI preset rows of a bundle written before only Same rules shared a track, with the
     * filter preset rules that shared one marked Same, as schema step 145 marked the stored
     * ones.
     *
     * @param array<int, mixed> $rows
     * @return array<int, mixed>
     */
    private static function withSameTrackRules(array $rows): array
    {
        foreach ($rows as $index => $row) {
            if (!is_array($row) || Cast::toString($row['type'] ?? '') !== 'filter' || !is_array($row['config'] ?? null)) {
                continue;
            }
            $config = $row['config'];
            $rules = $config[UiPreset::FILTER_RULES_KEY] ?? null;
            if (!is_array($rules) || !array_is_list($rules)) {
                continue;
            }
            $config[UiPreset::FILTER_RULES_KEY] = V145SameTrackRules::tiePooledRules($rules);
            $row['config'] = $config;
            $rows[$index] = $row;
        }

        return $rows;
    }

    /**
     * The UI preset rows of a bundle written before a style listed its columns, with each
     * style's one column moved into a list, as schema step 198 rewrote the stored ones.
     *
     * @param array<int, mixed> $rows
     * @return array<int, mixed>
     */
    private static function withStyleColumns(array $rows): array
    {
        foreach ($rows as $index => $row) {
            if (is_array($row) && Cast::toString($row['type'] ?? '') === 'style' && is_array($row['config'] ?? null)) {
                $row['config'] = V198StyleColumns::withColumns($row['config']);
                $rows[$index] = $row;
            }
        }

        return $rows;
    }

    /**
     * The UI preset rows of a bundle written before a track count of none was 0, with each rule
     * on an empty one as schema step 209 rewrote the stored ones.
     *
     * @param array<int, mixed> $rows
     * @return array<int, mixed>
     */
    private static function withTrackCountZeros(array $rows): array
    {
        foreach ($rows as $index => $row) {
            if (!is_array($row) || !is_array($row['config'] ?? null)) {
                continue;
            }
            $config = $row['config'];
            $type = Cast::toString($row['type'] ?? '');
            if ($type === 'style') {
                $config = V209TrackCountZeros::styleConfig($config);
            } elseif ($type === 'filter' && is_array($config[UiPreset::FILTER_RULES_KEY] ?? null)) {
                $config[UiPreset::FILTER_RULES_KEY] = V209TrackCountZeros::filterRules($config[UiPreset::FILTER_RULES_KEY]);
            }
            $row['config'] = $config;
            $rows[$index] = $row;
        }

        return $rows;
    }

    /**
     * The UI preset rows with each config in its present shape. A row of a version the app does
     * not know is left out and named.
     *
     * @param array<int, mixed> $rows
     * @param list<string> $skipped
     * @param-out list<string> $skipped
     * @return array<int, mixed>
     */
    private function withPresentShapes(array $rows, array &$skipped): array
    {
        foreach ($rows as $index => $row) {
            $type = is_array($row) ? Cast::toString($row['type'] ?? '') : '';
            if (!is_array($row) || !in_array($type, PresetFileReader::KINDS, true) || !is_array($row['config'] ?? null)) {
                continue;
            }
            $converted = $this->presetFileReader->presentConfig($type, $row['config'], $row['version'] ?? PresetShapes::FIRST);
            if ($converted->isFailure()) {
                $skipped[] = ucfirst($type) . ' preset ' . PresetNote::quote(Cast::toString($row['name'] ?? '')) . ' was left out. ' . ReaderMessage::of($converted);
                unset($rows[$index]);
                continue;
            }
            $row['config'] = $converted->getValue();
            $rows[$index] = $row;
        }

        return $rows;
    }

    /**
     * The task preset, schedule, or trigger rows of a bundle written before the rescan tasks and
     * options were joined, as schema step 200 rewrote the stored ones.
     *
     * @param array<mixed> $rows
     * @return list<mixed>
     */
    private static function withJoinedTasks(array $rows): array
    {
        return array_map(
            static fn(mixed $row): mixed => is_array($row) ? V200AskConnectionsToRescan::withJoinedTask(Cast::toStringKeyedArray($row)) : $row,
            array_values($rows),
        );
    }

    /**
     * The trigger rows of a file written before the tasks were renamed, with each name Tabularr
     * gave under the old name of the row's task now under the task's name, as schema steps 254,
     * 271, 274, 302, 303, and 310 renamed the stored triggers. Each rename follows the one before it, so a name
     * from before them all takes the name the task has now.
     *
     * The trigger wizard names a trigger after its source and its task, such as "Sonarr: Sync
     * Subtitle Files", and numbers the name from 2 when another trigger holds it, so only a name
     * of exactly that shape is renamed. A name a person wrote is kept as it is.
     *
     * @param list<mixed> $rows
     * @return list<mixed>
     */
    private static function withCurrentTaskNames(array $rows): array
    {
        return array_map(static function (mixed $row): mixed {
            if (!is_array($row)) {
                return $row;
            }
            $prefix = Trigger::sourceLabel(Cast::toString($row['source'] ?? '')) . ': ';
            foreach ([V254TaskCatalogNames::LABELS, V271LockTaskNames::LABELS, V274TvdbTaskName::LABELS, V302ShortenLongPaths::LABELS, V303RenameFilesTaskName::LABELS, V310EpisodeOrderGroupRules::TASK_LABELS] as $renames) {
                $labels = $renames[Cast::toString($row['task_key'] ?? '')] ?? null;
                if ($labels !== null && preg_match('/^' . preg_quote($prefix . $labels[0], '/') . '((?: [2-9]| [1-9][0-9]+)?)$/', Cast::toString($row['name'] ?? ''), $number) === 1) {
                    $row['name'] = $prefix . $labels[1] . $number[1];
                }
            }

            return $row;
        }, $rows);
    }

    /**
     * The fields a file carries for a name Tabularr made from a task's name, so the app that reads
     * the file draws the name with the task's name it has, and none for a name a person gave.
     *
     * @return array<string, string>
     */
    private static function generatedNameFields(?GeneratedName $name): array
    {
        return $name === null ? [] : ['name_kind' => $name->kind->value, 'name_prefix' => $name->prefix, 'name_suffix' => $name->suffix];
    }

    /**
     * The task preset or schedule rows of a bundle written before the option keys were renamed,
     * as schema step 238 rewrote the stored ones.
     *
     * @param array<mixed> $rows
     * @return list<mixed>
     */
    private static function withOptionKeys(array $rows): array
    {
        return array_map(static function (mixed $row): mixed {
            if (!is_array($row)) {
                return $row;
            }
            $task = Cast::toString($row['task_key'] ?? '');
            foreach (['options', 'config'] as $field) {
                if (is_array($row[$field] ?? null)) {
                    $row[$field] = V238TaskOptionKeys::options($task, $row[$field]);
                }
            }

            return $row;
        }, array_values($rows));
    }

    /**
     * The task preset rows of a file older than {@see TASK_DEFAULTS_VERSION}, with each option a
     * task's default turned off at that version held on where the row leaves it out, as schema
     * step V326 holds it in a stored preset. A row of another task, and options that are not a
     * map, stay as they are.
     *
     * @param array<mixed> $rows
     * @return list<mixed>
     */
    private static function withOldTaskDefaults(array $rows): array
    {
        return array_map(static function (mixed $row): mixed {
            if (!is_array($row)) {
                return $row;
            }
            $task = trim(Cast::toString($row['task_key'] ?? ''));
            if (!isset(V326TaskDefaultsMatchTheirNames::OLD_DEFAULTS[$task])) {
                return $row;
            }
            $field = !isset($row['options']) && isset($row['config']) ? 'config' : 'options';
            $options = $row[$field] ?? [];
            if (is_array($options) && ($options === [] || !array_is_list($options))) {
                $row[$field] = V326TaskDefaultsMatchTheirNames::options($task, Cast::toStringKeyedArray($options));
            }

            return $row;
        }, array_values($rows));
    }

    /**
     * The task preset or schedule rows of a file older than {@see LOG_FILE_VERSION}, with Write to
     * Log File on where it holds the old default, as schema step V337 turned it on in a stored row.
     *
     * @param array<mixed> $rows
     * @return list<mixed>
     */
    private static function withLogFiles(array $rows): array
    {
        return array_map(static function (mixed $row): mixed {
            if (!is_array($row)) {
                return $row;
            }
            $task = trim(Cast::toString($row['task_key'] ?? ''));
            foreach (['options', 'config'] as $field) {
                if (is_array($row[$field] ?? null) && !array_is_list($row[$field])) {
                    $row[$field] = V337SavedRunsWriteTheirLogFile::options($task, Cast::toStringKeyedArray($row[$field]));
                }
            }

            return $row;
        }, array_values($rows));
    }

    /**
     * The presets a schedule or trigger of a file older than {@see TASK_DEFAULTS_VERSION} runs
     * with. One of a task whose default turned off at that version that names no preset takes
     * the preset schema step V326 gives such a schedule or trigger, the one here when there is
     * one, so a second import shares it. Every other row keeps the presets it names.
     *
     * @param list<int> $presetIds
     * @return Result<list<int>>
     */
    private function withOldDefaultsPreset(string $taskKey, array $presetIds): Result
    {
        $old = V326TaskDefaultsMatchTheirNames::OLD_DEFAULTS[$taskKey] ?? null;
        if ($presetIds !== [] || $old === null) {
            return Result::successWithArray($presetIds, 'The row keeps its presets.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $presets = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($presets->isFailure()) {
            return $presets;
        }
        /** @var TaskPreset $preset */
        foreach ($presets->getValue() as $preset) {
            if ($preset->taskKey === $taskKey && !$preset->isBuiltIn()
                && $preset->description === V326TaskDefaultsMatchTheirNames::presetDescription($taskKey)
                && JsonEquality::same($preset->options, $old)) {
                return Result::successWithArray([$preset->id], 'The row takes the preset of the old defaults.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }
        $name = $this->taskPresetRepository->freeName(V326TaskDefaultsMatchTheirNames::PRESET_NAMES[$taskKey] ?? '', $taskKey)->log($this->resultHandler, __METHOD__);
        if ($name->isFailure()) {
            return $name;
        }
        $created = $this->taskPresetRepository
            ->createPreset($name->getValue(), $taskKey, V326TaskDefaultsMatchTheirNames::presetDescription($taskKey), $old)
            ->log($this->resultHandler, __METHOD__);
        if ($created->isFailure()) {
            return $created;
        }

        return Result::successWithArray([Cast::toInt($created->getValue())], 'The row takes a new preset of the old defaults.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The task preset or schedule rows of a file, without the options of Shorten Long Paths for
     * Windows that counted words, as schema step 302 removed the stored ones, so each takes the
     * default of the options that count characters. The file's format did not change with them,
     * so every file is read this way.
     *
     * @param array<mixed> $rows
     * @return list<mixed>
     */
    private static function withoutWordCounts(array $rows): array
    {
        return array_map(static function (mixed $row): mixed {
            if (!is_array($row)) {
                return $row;
            }
            $task = Cast::toString($row['task_key'] ?? '');
            foreach (['options', 'config'] as $field) {
                if (is_array($row[$field] ?? null)) {
                    $row[$field] = V302ShortenLongPaths::options($task, $row[$field]);
                }
            }

            return $row;
        }, array_values($rows));
    }

    /**
     * Whether an imported UI-preset group contains a style preset whose cached state
     * must be invalidated after the bulk write.
     *
     * @param array<int, mixed> $rows
     */
    private static function containsStylePreset(array $rows): bool
    {
        foreach ($rows as $row) {
            if (is_array($row) && Cast::toString($row['type'] ?? '') === 'style') {
                return true;
            }
        }

        return false;
    }

    /**
     * A one-line, human-readable account of what an import did.
     *
     * @param array<string, mixed> $summary
     */
    public static function describeSummary(array $summary): string
    {
        $parts = self::landedParts($summary);
        if ($parts !== []) {
            return 'Imported ' . implode(', ', $parts) . '.';
        }

        // A file whose every row was held back carries plenty, and its notes say why none landed.
        return Cast::toTrimmedNonEmptyStringList($summary['skipped'] ?? null) === []
            ? 'Nothing was imported, because the file carries nothing Tabularr reads.'
            : 'Nothing was imported. Import Notes says why.';
    }

    /**
     * Each part that landed, as a phrase such as `3 schedules`.
     *
     * @param array<string, mixed> $summary
     * @return list<string>
     */
    private static function landedParts(array $summary): array
    {
        $parts = [];
        foreach ([
            'settings'     => ['setting', 'settings'],
            'paths'        => ['favorite or recent path', 'favorite and recent paths'],
            'task_presets' => ['task preset', 'task presets'],
            'schedules'    => ['schedule', 'schedules'],
            'triggers'     => ['trigger', 'triggers'],
            'notifications' => ['notification target', 'notification targets'],
            'ui_presets'   => ['saved preset', 'saved presets'],
        ] as $key => [$singular, $plural]) {
            $count = Cast::toInt($summary[$key] ?? 0);
            if ($count > 0) {
                $parts[] = CountFormatter::withNoun($count, $singular, $plural);
            }
        }
        if (Cast::toString($summary['tags'] ?? '') !== '') {
            $parts[] = 'title tags';
        }

        $config = is_array($summary['config'] ?? null) ? $summary['config'] : [];
        foreach (['libraries' => ['library', 'libraries'], 'connections' => ['connection', 'connections']] as $key => [$singular, $plural]) {
            $count = Cast::toInt($config[$key] ?? 0);
            if ($count > 0) {
                $parts[] = CountFormatter::withNoun($count, $singular, $plural);
            }
        }
        if (Cast::toInt($config['global'] ?? 0) > 0) {
            $parts[] = 'Tabularr preferences';
        }
        if (Cast::toInt($summary['secrets'] ?? 0) > 0) {
            $parts[] = CountFormatter::withNoun(Cast::toInt($summary['secrets']), 'secret', 'secrets');
        }
        if (Cast::toInt($summary['machine'] ?? 0) > 0) {
            $parts[] = CountFormatter::withNoun(Cast::toInt($summary['machine']), 'machine setting', 'machine settings');
        }

        return $parts;
    }

    /**
     * The post-import report, built from what {@see importBundle()} returned and the file it
     * was given.
     *
     * It lives here rather than in the controller because every label in it is this
     * class's vocabulary, {@see GROUP_LABELS}, and because the report has to survive a
     * summary written by an older shape of this method. The JSON API hands the same array
     * back to clients, so every read is defensive.
     *
     * @param array<string, mixed> $summary as returned by {@see importBundle()}
     * @param array<string, mixed> $payload the bundle that was applied, for its own metadata
     */
    public static function outcomeOf(array $summary, array $payload): ImportOutcome
    {
        $config = is_array($summary['config'] ?? null) ? $summary['config'] : [];

        // Every row is listed, zeros included. A group that landed nothing is what a
        // reader comes here to check, and omitting its row answers "did my schedules
        // arrive?" with silence, which is the failure mode this report exists to end.
        $counts = [];
        foreach ([
            self::GROUP_SETTINGS     => Cast::toInt($summary['settings'] ?? 0),
            self::GROUP_PATHS        => Cast::toInt($summary['paths'] ?? 0),
            self::GROUP_TASK_PRESETS => Cast::toInt($summary['task_presets'] ?? 0),
            self::GROUP_SCHEDULES    => Cast::toInt($summary['schedules'] ?? 0),
            self::GROUP_TRIGGERS     => Cast::toInt($summary['triggers'] ?? 0),
            self::GROUP_NOTIFICATIONS => Cast::toInt($summary['notifications'] ?? 0),
            self::GROUP_UI_PRESETS   => Cast::toInt($summary['ui_presets'] ?? 0),
        ] as $group => $count) {
            $counts[] = ['label' => self::groupLabel($group), 'count' => $count];
        }
        // The config group is three separate figures on screen: "Libraries & connections" is
        // the right name for a checkbox and the wrong one for a row of numbers.
        $counts[] = ['label' => 'Libraries', 'count' => Cast::toInt($config['libraries'] ?? 0)];
        $counts[] = ['label' => 'Connections', 'count' => Cast::toInt($config['connections'] ?? 0)];
        $counts[] = ['label' => 'Tabularr Preferences', 'count' => Cast::toInt($config['global'] ?? 0)];
        if (($summary['sealed'] ?? false) === true) {
            $counts[] = ['label' => self::groupLabel(self::GROUP_SECRETS), 'count' => Cast::toInt($summary['secrets'] ?? 0)];
            $counts[] = ['label' => self::groupLabel(self::GROUP_MACHINE), 'count' => Cast::toInt($summary['machine'] ?? 0)];
        }

        return new ImportOutcome(
            headline    : self::describeSummary($summary),
            counts      : $counts,
            tags        : Cast::toString($summary['tags'] ?? ''),
            missingPaths: Cast::toTrimmedNonEmptyStringList($config['missing_paths'] ?? null),
            keysNeeded  : Cast::toTrimmedNonEmptyStringList($config['keys_needed'] ?? null),
            changedTriggerUrls: self::changedTriggerUrls($summary['trigger_urls'] ?? null),
            replacedPresets: Cast::toTrimmedNonEmptyStringList($summary['replaced_presets'] ?? null),
            switchedOff : self::switchedOffLines($summary['switched_off'] ?? null),
            notes       : Cast::toTrimmedNonEmptyStringList($summary['skipped'] ?? null),
            exportedAt  : SettingsBundleCipher::exportedAt($payload),
            version     : Cast::toInt($payload['version'] ?? 1),
        );
    }

    /**
     * The summary's changed trigger URLs, read defensively like the rest of the summary.
     *
     * @return list<array{name: string, oldPath: string, newPath: string}>
     */
    private static function changedTriggerUrls(mixed $rows): array
    {
        $changed = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row) || Cast::toString($row['new_path'] ?? '') === '') {
                continue;
            }
            $changed[] = [
                'name'    => Cast::toString($row['name'] ?? ''),
                'oldPath' => Cast::toString($row['old_path'] ?? ''),
                'newPath' => Cast::toString($row['new_path']),
            ];
        }

        return $changed;
    }

    /**
     * The summary's switched off rows as the report lists them, read defensively like the rest.
     *
     * @return list<string>
     */
    private static function switchedOffLines(mixed $rows): array
    {
        $lines = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $name = is_array($row) ? trim(Cast::toString($row['name'] ?? '')) : '';
            if (is_array($row) && $name !== '') {
                $lines[] = $name . ': ' . ImportSwitchedOff::describe(Cast::toString($row['kind'] ?? ''), Cast::toString($row['reason'] ?? ''));
            }
        }

        return $lines;
    }

    // Favorites and recent paths

    /** @return Result<array<string, list<mixed>>> */
    private function exportPaths(): Result
    {
        $settings = $this->appSettingsRepository->listRaw()->log($this->resultHandler, __METHOD__);
        if ($settings->isFailure()) {
            return Result::databaseFailure('Favorites and recent paths could not be read: ' . ReaderMessage::of($settings))->withFailureReason(MessageAudience::Reader)->withCause($settings)->withCategory(LogCategory::forClass(self::class));
        }
        $section = array_fill_keys(array_values(self::PATH_KEYS), []);
        foreach ($settings->getValue() as $row) {
            $key = is_array($row) ? Cast::toString($row['key'] ?? '') : '';
            if (isset(self::PATH_KEYS[$key])) {
                $list = Json::decodeValue(Cast::toString($row['value'] ?? ''), $jsonError);
                $section[self::PATH_KEYS[$key]] = is_array($list) ? array_values($list) : [];
            }
        }

        /** @var Result<array<string, list<mixed>>> $result */
        $result = Result::successWithArray($section, 'Exported favorites and recent paths.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Writes each list the section carries over this installation's, and counts the folders.
     *
     * @param array<string, mixed> $section
     * @return Result<int>
     */
    private function importPaths(array $section): Result
    {
        $count = 0;
        foreach (self::PATH_KEYS as $key => $name) {
            if (!is_array($section[$name] ?? null)) {
                continue;
            }
            $list = array_values($section[$name]);
            $saved = $this->appSettingsRepository->upsertRaw($key, Json::encodeValue($list) ?? '[]')
                ->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return Result::databaseFailure('Could not save ' . LogText::name($name) . ': ' . ReaderMessage::of($saved))->withFailureReason(MessageAudience::Reader)->withCause($saved)->withCategory(LogCategory::forClass(self::class));
            }
            $count += count($list);
        }

        return Result::successWithInt($count, 'Imported ' . $count . ' favorite and recent path(s).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The bundle inside the `{ok, data}` envelope of a file the API served, or the payload itself.
     * The import, the password question and the dialog's counts all read a file this way.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function withoutEnvelope(array $payload): array
    {
        return !isset($payload['version']) && is_array($payload['data'] ?? null) ? Cast::toStringKeyedArray($payload['data']) : $payload;
    }

    /**
     * The bundle without a section that is not the list every export writes. The import dialog
     * counts lists alone, so a section in another shape would apply rows the dialog never showed.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function withListSections(array $payload): array
    {
        foreach ([self::GROUP_SETTINGS, self::GROUP_TASK_PRESETS, 'presets', self::GROUP_SCHEDULES, self::GROUP_TRIGGERS, self::GROUP_NOTIFICATIONS, self::GROUP_UI_PRESETS] as $section) {
            if (is_array($payload[$section] ?? null) && !array_is_list($payload[$section])) {
                unset($payload[$section]);
            }
        }
        $config = $payload[self::GROUP_CONFIG] ?? null;
        if (is_array($config)) {
            foreach (['libraries', 'connections'] as $section) {
                if (is_array($config[$section] ?? null) && !array_is_list($config[$section])) {
                    unset($config[$section]);
                }
            }
            $payload[self::GROUP_CONFIG] = $config;
        }

        return $payload;
    }

    /**
     * A bundle older than {@see PATHS_VERSION} with its favorites and recent paths moved out
     * of the `settings` rows into the `paths` group, where this format keeps them.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function withPathsGroup(array $payload, int $version): array
    {
        $rows = $payload[self::GROUP_SETTINGS] ?? null;
        if ($version >= self::PATHS_VERSION || !is_array($rows)) {
            return $payload;
        }
        $paths = [];
        $settings = [];
        foreach ($rows as $row) {
            $key = is_array($row) ? Cast::toString($row['key'] ?? '') : '';
            if (!isset(self::PATH_KEYS[$key])) {
                $settings[] = $row;
                continue;
            }
            $list = Json::decodeValue(Cast::toString($row['value'] ?? ''), $jsonError);
            $paths[self::PATH_KEYS[$key]] = is_array($list) ? array_values($list) : [];
        }
        $payload[self::GROUP_SETTINGS] = $settings;
        if ($paths !== []) {
            $payload[self::GROUP_PATHS] = $paths;
        }

        return $payload;
    }

    // Settings

    /** @return Result<list<array<string, mixed>>> */
    private function exportSettings(): Result
    {
        $settings = $this->appSettingsRepository->listRaw()->log($this->resultHandler, __METHOD__);
        if ($settings->isFailure()) {
            return Result::databaseFailure('Settings could not be read: ' . ReaderMessage::of($settings))->withFailureReason(MessageAudience::Reader)->withCause($settings)->withCategory(LogCategory::forClass(self::class));
        }

        // The filter runs on the way out as well as in. A bundle that contains another
        // deployment's db_dir is a hazard even when this app refuses to apply it, and the
        // same argument covers the run-state keys, because an exported `repair.*` flag is a
        // hazard for the installation that imports it.
        $fileBackedKeys = $this->settingsStoreReader->fileBackedKeyLookup();
        $index = $this->references->index()->log($this->resultHandler, __METHOD__);
        if ($index->isFailure()) {
            return $index;
        }

        $rows = [];
        foreach ($settings->getValue() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = Cast::toString($row['key'] ?? '');
            if ($key === '' || isset($fileBackedKeys[$key]) || self::isNonPortableSettingKey($key) || isset(self::PATH_KEYS[$key])) {
                continue;
            }
            if (!isset(SettingsRegistry::definitions()[$key])) {
                continue;
            }

            $exported = [
                'key'   => $key,
                'value' => Cast::toString($row['value'] ?? ''),
            ];

            if (PresetSelectionSettings::isTranslated($key)) {
                $translated = $this->presetSelectionSettings->toNames($key, $exported['value']);
                if ($translated->isFailure()) {
                    return $translated;
                }
                $exported['value'] = $translated->getValue()['value'];
                // Only when there is a selection to name. A word like `__all__` means
                // something on its own and travels as the plain value.
                if ($translated->getValue()['preset_names'] !== []) {
                    $exported['preset_names'] = $translated->getValue()['preset_names'];
                }
            }
            if ($key === DefaultLibrarySetting::key()) {
                $exported = ['key' => $key] + DefaultLibrarySetting::export($exported['value'], $index->getValue());
            }

            $rows[] = $exported;
        }

        /** @var Result<list<array<string, mixed>>> $result */
        $result = Result::successWithArray($rows, 'Exported ' . count($rows) . ' setting(s).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * @param array<int|string, mixed> $rows
     * @param int $version the bundle's format
     * @param list<string> $skipped
     * @param array<string, list<string>> $deferredSelections Filled with the preset
     *        selections to resolve once the ui_presets group has been applied.
     * @return Result<int>
     */
    private function importSettings(array $rows, int $version, array &$skipped, array &$deferredSelections): Result
    {
        $fileBackedKeys = $this->settingsStoreReader->fileBackedKeyLookup();
        $imported = 0;
        $rejected = 0;
        $stateRejected = 0;
        $unknownRejected = 0;
        $valueRejected = 0;
        $unnamedDefaults = [];
        $mergeOwed = false;
        $index = $this->references->index()->log($this->resultHandler, __METHOD__);
        if ($index->isFailure()) {
            return $index;
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            // A bundle written before V160 names the Media Table's state `media_browser.*`, one
            // written before V245 names Dim Folder Rows, and one written before V252 calls the
            // Posters view Titles.
            [$key, $bundledValue] = V252PostersView::currentSetting(...V245FolderRowStyle::currentSetting(
                V160MediaTableSettings::currentKey(trim(Cast::toString($row['key'] ?? ''))),
                Cast::toString($row['value'] ?? ''),
            ));
            // A bundle written before V343 holds the Auto-accept Output switch.
            if ($version < self::FINISHED_OUTPUT_VERSION) {
                [$key, $bundledValue] = V343FinishedOutputValues::setting($key, $bundledValue);
            }
            if ($key === '') {
                continue;
            }
            if (isset($fileBackedKeys[$key])) {
                $this->logger->notice(
                    'Import skipped config.json-owned key=' . $key
                    . '; infrastructure config stays with this deployment.',
                    LogCategory::forClass(self::class),
                );
                $rejected++;
                continue;
            }
            // Rejected on the way in as well as filtered on the way out: bundles written
            // before this rule existed still carry these rows, and a `repair.*` marker
            // from such a file would switch off a backfill this installation still needs.
            if (self::isNonPortableSettingKey($key)) {
                $this->logger->notice(
                    'Import skipped run-state key=' . $key
                    . '; migration/repair markers and sync ledgers belong to one installation.',
                    LogCategory::forClass(self::class),
                );
                $stateRejected++;
                continue;
            }
            if (!isset(SettingsRegistry::definitions()[$key])) {
                $unknownRejected++;
                continue;
            }

            $value = $bundledValue;

            if (PresetSelectionSettings::isTranslated($key)) {
                $names = [];
                foreach (is_array($row['preset_names'] ?? null) ? $row['preset_names'] : [] as $name) {
                    $name = trim(Cast::toString($name));
                    if ($name !== '') {
                        $names[] = $name;
                    }
                }
                if ($names !== []) {
                    $deferredSelections[$key] = $names;
                    continue;
                }
                // There are no names. A word means the same thing anywhere and passes through.
                // A bundle written before selections traveled by name holds row ids, and an id
                // points at whichever preset holds it here. A last-used setting lands on nothing
                // selected, and a default keeps the value it has here.
                if (!PresetSelectionSettings::isWord($key, $value)) {
                    $label = PresetSelectionSettings::defaultLabel($key);
                    if ($label !== null) {
                        if (PresetSelectionSettings::isIdList($value)) {
                            $unnamedDefaults[$label] = $label;
                        } else {
                            $valueRejected++;
                        }
                        continue;
                    }
                    $value = PresetSelectionSettings::sentinelFor($key);
                }
                $value = trim($value);
            }
            if ($key === DefaultLibrarySetting::key()) {
                ['value' => $value, 'note' => $note] = DefaultLibrarySetting::import($value, $row[DefaultLibrarySetting::LIBRARIES] ?? null, $index->getValue());
                if ($note !== '') {
                    $skipped[] = $note;
                }
                if ($value === null) {
                    continue;
                }
            }

            // The page that owns a setting checks its value, and a file reaches the store without it.
            if (!SettingsRegistry::acceptsStoredValue($key, $value)) {
                $valueRejected++;
                continue;
            }

            $before = in_array($key, self::MERGE_SETTINGS, true) ? $this->storedSetting($key) : null;
            $saved = $this->appSettingsRepository->upsertRaw($key, $value)
                ->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return Result::databaseFailure('Could not save setting ' . $key . ': ' . ReaderMessage::of($saved))->withFailureReason(MessageAudience::Reader)->withCause($saved)->withCategory(LogCategory::forClass(self::class));
            }
            $imported++;
            $mergeOwed = $mergeOwed || (in_array($key, self::MERGE_SETTINGS, true) && $this->storedSetting($key) !== $before);
        }

        // Their page queues Rebuild Title Metadata. After an import the next scan merges.
        if ($mergeOwed) {
            $this->scanOwedMerges->record(0)->log($this->resultHandler, __METHOD__);
        }

        if ($rejected > 0) {
            $skipped[] = CountFormatter::withNoun($rejected, 'setting keeps', 'settings keep')
                . " this installation's value, because each installation sets its own folders and hub address.";
        }
        if ($stateRejected > 0) {
            $skipped[] = CountFormatter::withNoun($stateRejected, 'run state marker was', 'run state markers were')
                . ' skipped, because each installation keeps its own.';
        }
        if ($unknownRejected > 0) {
            $skipped[] = CountFormatter::withNoun($unknownRejected, 'setting was', 'settings were')
                . ' skipped, because this version does not have ' . ($unknownRejected === 1 ? 'it.' : 'them.');
        }

        if ($valueRejected > 0) {
            $skipped[] = CountFormatter::withNoun($valueRejected, 'setting keeps', 'settings keep')
                . " this installation's value, because the file's value is not one the setting takes.";
        }
        if ($unnamedDefaults !== []) {
            $skipped[] = ListWords::joined(array_values($unnamedDefaults)) . (count($unnamedDefaults) === 1 ? ' keeps' : ' keep')
                . " this installation's value, because an older version wrote the file and did not name the presets.";
        }

        if ($version < self::TB_PREFIX_VERSION) {
            $kept = $this->keepPreviousVersionTagPrefix();
            if ($kept->isFailure()) {
                return $kept;
            }
        }

        return Result::successWithInt($imported, 'Imported ' . $imported . ' setting(s).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    private function storedSetting(string $key): mixed
    {
        $stored = $this->appSettingsRepository->getByKey($key)->log($this->resultHandler, __METHOD__);

        return $stored->isSuccess() ? $stored->getValue()['value'] ?? null : null;
    }

    /**
     * Stores the prefix MB when neither the bundle nor this install stores a valid one.
     *
     * A bundle older than {@see TB_PREFIX_VERSION} comes from an install that tagged files MB
     * by default, so its files keep matching only under MB, as V161 keeps them on an upgrade.
     * A prefix the bundle or this install stores is left alone.
     *
     * @return Result<null>
     */
    private function keepPreviousVersionTagPrefix(): Result
    {
        $stored = $this->appSettingsRepository->getByKey(V161VersionTagPrefix::KEY)->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return Result::databaseFailure('Could not read the version-tag prefix: ' . ReaderMessage::of($stored))->withFailureReason(MessageAudience::Reader)->withCause($stored)->withCategory(LogCategory::forClass(self::class));
        }
        $value = $stored->getValue()['value'] ?? null;
        if (!V161VersionTagPrefix::readsAsDefault(is_string($value) ? $value : null)) {
            return Result::success('The version-tag prefix is already stored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $saved = $this->appSettingsRepository->upsertRaw(V161VersionTagPrefix::KEY, V161VersionTagPrefix::KEPT_PREFIX)
            ->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return Result::databaseFailure('Could not save the version-tag prefix: ' . ReaderMessage::of($saved))->withFailureReason(MessageAudience::Reader)->withCause($saved)->withCategory(LogCategory::forClass(self::class));
        }
        $this->logger->info('Stored the version-tag prefix MB, which the install that wrote this bundle tagged files with.', LogCategory::forClass(self::class));

        return Result::success('The version-tag prefix stays MB.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes the deferred preset selections, now that the presets they name exist here.
     *
     * A preset that is not here is left out and named. When none is here, a last-used setting
     * lands on nothing selected and a default keeps the value it has here.
     *
     * @param array<string, list<string>> $selections
     * @param bool $lockedStylePreset whether a style preset named Default is the locked one
     * @param list<string> $skipped
     * @return Result<int>
     */
    private function applyPresetSelections(array $selections, bool $lockedStylePreset, array &$skipped): Result
    {
        $written = 0;
        $unresolved = [];
        $leftOut = [];

        foreach ($selections as $key => $names) {
            $resolved = $this->presetSelectionSettings->toLocalValue($key, $names);
            if ($resolved->isFailure()) {
                return $resolved;
            }
            ['value' => $value, 'missing' => $missing] = $resolved->getValue();

            $label = PresetSelectionSettings::defaultLabel($key);
            if ($label !== null) {
                if ($missing !== []) {
                    $skipped[] = self::missingDefaultNote($label, $missing, $value === null);
                }
                if ($value === null) {
                    continue;
                }
            } else {
                foreach ($missing as $name) {
                    if ($lockedStylePreset && PresetSelectionSettings::isLockedStylePreset($key, $name)) {
                        continue;
                    }
                    if ($value === null) {
                        $unresolved[] = $name;
                    } else {
                        $leftOut[] = $name;
                    }
                }
            }

            $saved = $this->appSettingsRepository->upsertRaw($key, $value ?? PresetSelectionSettings::sentinelFor($key))
                ->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return Result::databaseFailure('Could not save setting ' . $key . ': ' . ReaderMessage::of($saved))->withFailureReason(MessageAudience::Reader)->withCause($saved)->withCategory(LogCategory::forClass(self::class));
            }
            $written++;
        }

        if ($unresolved !== []) {
            $skipped[] = 'The Media Table opens on its default presets, because these last-used presets are not here: '
                . implode(', ', array_unique($unresolved)) . '.';
        }
        if ($leftOut !== []) {
            $skipped[] = 'These last-used presets were left out, because they are not here: ' . implode(', ', array_unique($leftOut)) . '.';
        }

        return Result::successWithInt($written, 'Wrote ' . $written . ' preset selection(s).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What the report says of a default whose presets are not all here.
     *
     * @param non-empty-list<string> $missing
     */
    private static function missingDefaultNote(string $label, array $missing, bool $keepsOwn): string
    {
        $one = count($missing) === 1;
        $presets = 'the ' . ($one ? 'preset ' : 'presets ') . ListWords::joined(array_map(PresetNote::quote(...), $missing));

        return $keepsOwn
            ? $label . " keeps this installation's value, because " . $presets . ($one ? ' is' : ' are') . ' not here.'
            : $label . ' was set without ' . $presets . ', which ' . ($one ? 'is' : 'are') . ' not here.';
    }

    /**
     * Whether a bundle's style preset named Default is the locked one that installs had before
     * V207. A bundle carries every preset of the user's own, so one that carries its presets and
     * none of that name selected the locked one, which held no styles.
     *
     * @param array<int|string, mixed> $payload
     */
    private static function namesLockedStylePreset(array $payload): bool
    {
        $rows = $payload[self::GROUP_UI_PRESETS] ?? null;
        if (!is_array($rows)) {
            return false;
        }
        foreach ($rows as $row) {
            if (is_array($row) && Cast::toString($row['type'] ?? '') === 'style' && strcasecmp(trim(Cast::toString($row['name'] ?? '')), PresetSelectionSettings::LOCKED_STYLE_PRESET) === 0) {
                return false;
            }
        }

        return true;
    }

    // Schedules

    /**
     * Schedules travel by name and never by row id, because `schedule_task_presets` links
     * presets by AUTOINCREMENT id, which means nothing on the machine the bundle lands
     * on. Each preset travels as a {@see TaskPresetReferences} reference.
     *
     * @return Result<list<array<string, mixed>>>
     */
    private function exportSchedules(): Result
    {
        $schedules = $this->scheduleRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($schedules->isFailure()) {
            return Result::databaseFailure('Schedules could not be read: ' . ReaderMessage::of($schedules))->withFailureReason(MessageAudience::Reader)->withCause($schedules)->withCategory(LogCategory::forClass(self::class));
        }

        $references = $this->presetReferences();
        if ($references->isFailure()) {
            return $references;
        }
        $index = $this->references->index()->log($this->resultHandler, __METHOD__);
        if ($index->isFailure()) {
            return $index;
        }

        $rows = [];
        /** @var Schedule $schedule */
        foreach ($schedules->getValue() as $schedule) {
            // A connection's own tag sync schedule travels in the Title Tags group, keyed by the
            // connection's config key, because its row key holds a row id of this installation.
            if (TitleTagSyncSchedules::owns($schedule->systemKey)) {
                continue;
            }
            $rows[] = [
                'schedule_name'  => $schedule->scheduleName,
                'kind'           => $schedule->kind,
                'system_key'     => $schedule->systemKey ?? '',
                'task_key'        => $schedule->taskKey,
                ...$this->optionReferences->export($schedule->taskKey, $schedule->options, $index->getValue()),
                'options_version' => $schedule->optionsVersion ?? TaskOptionHistory::VERSION,
                'target_paths'   => $schedule->targetPaths,
                'interval_value' => $schedule->intervalValue,
                'interval_mode'  => $schedule->intervalMode,
                'interval_unit'  => $schedule->intervalUnit,
                'anchor_time'    => $schedule->anchorTime ?? '',
                'run_days'       => $schedule->runDays ?? '',
                'start_date'     => $schedule->startDate ?? '',
                'enabled'        => $schedule->enabled,
                'presets'        => $references->getValue()->export($schedule->presetIds),
                // next_due_at, last_run_at and last_job_id are this installation's run
                // history, not configuration. next_due_at is recomputed on import.
            ];
        }

        /** @var Result<list<array<string, mixed>>> $result */
        $result = Result::successWithArray($rows, 'Exported ' . count($rows) . ' schedule(s).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Upserts user schedules on their name, and takes a built-in schedule's cadence and switch.
     *
     * A sealed file sets each switch. In a plain one, a schedule that is new or whose task,
     * presets, options, paths, cadence, or mode differs here arrives off, one that differs in
     * nothing keeps its state, and the file can only turn it off. A plain file's row is skipped
     * and named when its task does not exist here or its new interval is under the floor
     * Settings, Schedules saves with. The file's own floor takes effect after the import.
     *
     * A row of either kind of file is skipped and named when a preset it names is not here, or its
     * options name something that is not, because the schedule without either runs over more.

     *
     * A schedule of a file older than {@see TASK_DEFAULTS_VERSION} takes its presets through
     * {@see withOldDefaultsPreset()}, so one that relied on a default that turned off keeps the work.
     *
     * @param array<int|string, mixed> $rows
     * @param list<string> $skipped
     * @return Result<int>
     */
    private function importSchedules(array $rows, int $version, bool $isSealed, LeftOutPresets $leftOut, ImportSwitchedOff $switchedOff, array &$skipped): Result
    {
        $references = $this->presetReferences();
        if ($references->isFailure()) {
            return $references;
        }
        $stored = $this->userSchedulesByName();
        if ($stored->isFailure()) {
            return $stored;
        }
        $index = $this->optionIndex($leftOut);
        if ($index->isFailure()) {
            return $index;
        }
        $unclaimed = $stored->getValue();

        $now = $this->scheduleClock->now();
        $minimumMinutes = $this->config->settingInt(ScheduleIntervalFloor::SETTING);
        $imported = 0;
        $unknownSystemKeys = 0;

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $name = trim(Cast::toString($row['schedule_name'] ?? ''));
            $taskKey = trim(Cast::toString($row['task_key'] ?? ''));
            $systemKey = trim(Cast::toString($row['system_key'] ?? ''));
            $isSystem = Cast::toString($row['kind'] ?? Schedule::KIND_USER) === Schedule::KIND_SYSTEM;
            $enabled = (bool) ($row['enabled'] ?? true);
            $mode = Cast::toString($row['interval_mode'] ?? Schedule::MODE_FIXED) === Schedule::MODE_AUTOMATIC ? Schedule::MODE_AUTOMATIC : Schedule::MODE_FIXED;

            $unit = Cast::toString($row['interval_unit'] ?? ScheduleCadence::UNIT_DAYS);
            $unit = ScheduleCadence::isValidUnit($unit) ? $unit : ScheduleCadence::UNIT_DAYS;
            $cadence = new ScheduleCadence(
                ScheduleCadence::isCalendarUnit($unit) ? 1 : max(1, Cast::toInt($row['interval_value'] ?? 1)),
                $unit,
                ScheduleCadence::normalizeAnchorTime(Cast::toString($row['anchor_time'] ?? '')),
                ScheduleCadence::normalizeRunDays($unit, Cast::toString($row['run_days'] ?? '')),
                $unit === ScheduleCadence::UNIT_DAYS ? ScheduleCadence::normalizeStartDate(Cast::toString($row['start_date'] ?? '')) : null,
            );
            if ($isSystem && $version < self::CALENDAR_VERSION) {
                [$cadence, $mode] = ScheduleSeeder::currentSeedFor($systemKey, $cadence, $mode) ?? [$cadence, $mode];
            }
            if (!$cadence->isComplete()) {
                $skipped[] = 'Schedule "' . ($name !== '' ? $name : $systemKey) . '" was skipped, because the days it runs on cannot be read.';
                continue;
            }
            $nextDue = $cadence->nextDueUtcAfter($now);

            if ($isSystem) {
                // A system schedule is created by ScheduleSeeder, never by a file: its name,
                // task and options are fixed by code, and only cadence + enabled are the
                // user's to carry. A system_key this install does not seed would otherwise
                // become a row pointing at a task that cannot run here.
                // A connection's own tag sync schedule arrives with its sync settings in the
                // Title tags group, and its key names a row id of the installation that wrote it.
                if ($systemKey === '' || TitleTagSyncSchedules::owns($systemKey)) {
                    continue;
                }
                $existing = $this->scheduleRepository->getBySystemKey($systemKey);
                if ($existing->isFailure()) {
                    // Only "this install does not seed that key" is a skip. Any other
                    // failure is a database error, and counting it as an unknown key would
                    // let a broken import report success with a friendly footnote.
                    if (!$existing->isSubtype(ResultSubtype::FileNotFoundFailure)) {
                        $existing->log($this->resultHandler, __METHOD__);
                        return Result::databaseFailure(
                            'Could not look up system schedule ' . $systemKey . ': ' . ReaderMessage::of($existing),
                        )->withFailureReason(MessageAudience::Reader)->withCause($existing)->withCategory(LogCategory::forClass(self::class));
                    }
                    $this->logger->notice(
                        'Import skipped unknown system schedule key=' . $systemKey
                        . '; system schedules are seeded by this installation, not by a bundle.',
                        LogCategory::forClass(self::class),
                    );
                    $unknownSystemKeys++;
                    continue;
                }
                $here = $existing->getValue();
                if ($mode === Schedule::MODE_AUTOMATIC && !$this->automaticInterval->isEligible($here)) {
                    $mode = Schedule::MODE_FIXED;
                    $skipped[] = 'Schedule "' . $here->scheduleName . '" runs on a Fixed interval, because Automatic is not available for it here.';
                }
                if (!$isSealed && $here->runsAt($cadence, $mode)) {
                    $off = $this->keepOrTurnOff($here, $enabled, $switchedOff);
                    if ($off->isFailure()) {
                        return $off;
                    }
                    $imported++;
                    continue;
                }
                if ($mode === Schedule::MODE_AUTOMATIC) {
                    // A failed resolve keeps the imported cadence. The first fire derives the
                    // interval again, so one unreadable history does not abort the import.
                    $resolved = $this->automaticInterval->resolve($here)->log($this->resultHandler, __METHOD__);
                    if ($resolved->isSuccess()) {
                        $cadence = $cadence->withDayCount($resolved->getValue()->asInt());
                        $nextDue = $cadence->nextDueUtcAfter($now);
                    }
                }
                $refusal = $isSealed ? '' : ScheduleIntervalFloor::refusal($cadence, $minimumMinutes);
                if ($refusal !== '') {
                    $skipped[] = 'Schedule "' . $here->scheduleName . '" was skipped. ' . $refusal;
                    continue;
                }
                $cadence = self::countedFrom($cadence, $here->startDate, $now);
                $nextDue = $cadence->nextDueUtcAfter($now);
                $updated = $this->scheduleRepository
                    ->updateSystemCadence($here->id, $cadence, $isSealed && $enabled, $nextDue, $mode)
                    ->log($this->resultHandler, __METHOD__);
                if ($updated->isFailure()) {
                    return Result::databaseFailure('Could not update system schedule ' . $systemKey . ': ' . ReaderMessage::of($updated))->withFailureReason(MessageAudience::Reader)->withCause($updated)->withCategory(LogCategory::forClass(self::class));
                }
                if (!$isSealed) {
                    self::noteSchedule($switchedOff, $here->id, $here->scheduleName, $enabled, $here->enabled);
                }
                $imported++;
                continue;
            }

            if ($mode === Schedule::MODE_AUTOMATIC) {
                $skipped[] = 'Schedule "' . $name . '" runs on a Fixed interval, because Automatic is available only for built-in schedules.';
            }

            if ($name === '' || $taskKey === '') {
                continue;
            }
            if (!$isSealed && $this->taskRegistry->get($taskKey) === null) {
                $skipped[] = 'Schedule "' . $name . '" was skipped, because its task does not exist here.';
                continue;
            }
            $presets = $this->presetsOf($row, $version >= self::PRESET_UIDS_VERSION, $taskKey, $references->getValue(), $leftOut);
            if ($presets['refusal'] !== '') {
                $skipped[] = 'Schedule "' . $name . '" was skipped. ' . $presets['refusal'];
                continue;
            }
            $presetIds = $presets['ids'];
            if ($version < self::TASK_DEFAULTS_VERSION) {
                $given = $this->withOldDefaultsPreset($taskKey, $presetIds);
                if ($given->isFailure()) {
                    return Result::databaseFailure('Could not give schedule ' . LogText::name($name) . ' its preset: ' . ReaderMessage::of($given))->withFailureReason(MessageAudience::Reader)->withCause($given)->withCategory(LogCategory::forClass(self::class));
                }
                $presetIds = Cast::toUniquePositiveIntList($given->getValue());
            }

            $read = $this->localOptions($taskKey, $row['options'] ?? [], $row, $version, $index->getValue());
            if ($read->refusal !== '') {
                $skipped[] = 'Schedule "' . $name . '" was skipped. ' . $read->refusal;
                continue;
            }
            // A file holds the options in the version it saved them in, and one older than the
            // version holds no version, which is the first.
            $options = SavedTaskOptions::forRun($this->taskRegistry->get($taskKey), $read->options, Cast::toInt($row['options_version'] ?? 0), $presetIds === []);
            $targetPaths = self::targetPaths($row['target_paths'] ?? []);
            if ($targetPaths === null) {
                $skipped[] = 'Schedule "' . $name . '" was skipped. Its paths cannot be read.';
                continue;
            }

            // A schedule of a task that can no longer run on one is imported, because a person
            // made it, but it stays off whatever the file says, as the scheduler would turn it off.
            // A schedule whose preset sets an option its task refuses on a schedule, such as an
            // Edit Tracks rule that removes a track by its position, is imported as it is,
            // because changing the preset makes it run, and the report says it will not run.
            // An option the file gives the schedule itself that the task refuses is left out,
            // because the Schedules page shows no option of a schedule itself, so a person could
            // neither see nor change it, and the schedule then runs with its preset.
            $definition = $this->taskRegistry->get($taskKey);
            $taskRefusal = $definition?->scheduleRefusal();
            if ($taskRefusal !== null) {
                $enabled = false;
                $skipped[] = 'Schedule "' . $name . '" was imported turned off. ' . $taskRefusal;
            } elseif ($definition !== null && TaskScheduleRefusal::guardsOptions($definition)) {
                $presets = $this->readPresets($taskKey, $presetIds);
                $optionRefusal = $presets === null ? null : TaskScheduleRefusal::ofOptions($definition, $presets, $options);
                if ($presets !== null && $optionRefusal !== null) {
                    $leaveOut = TaskScheduleRefusal::ownOptionsToLeaveOut($definition, $presets, $options);
                    if ($leaveOut === []) {
                        $skipped[] = 'Schedule "' . $name . '" was imported, but it does not run until its preset changes. ' . $optionRefusal;
                    } else {
                        $options = array_diff_key($options, array_flip($leaveOut));
                        $skipped[] = 'Schedule "' . $name . '" was imported without ' . self::optionNames($definition, $leaveOut)
                            . ' that the file gave it, so it takes ' . (count($leaveOut) === 1 ? 'that option' : 'those options')
                            . ' from its preset or from the task\'s defaults and runs. ' . $optionRefusal;
                    }
                }
            }

            $does = fn(Schedule $schedule): bool => $schedule->taskKey === $taskKey
                && $schedule->presetIds === Cast::toUniquePositiveIntList($presetIds)
                && JsonEquality::same($this->optionReferences->canonical($taskKey, SavedTaskOptions::forRun($definition, $schedule->options, $schedule->optionsVersion ?? TaskOptionHistory::VERSION, $schedule->presetIds === [])), $options)
                && $schedule->targetPaths === $targetPaths
                && $schedule->runsAt($cadence, Schedule::MODE_FIXED);
            $here = self::claim($unclaimed, $name, $does);
            if (!$isSealed && $here !== null && $does($here)) {
                $off = $this->keepOrTurnOff($here, $enabled, $switchedOff);
                if ($off->isFailure()) {
                    return $off;
                }
                self::noteLeftOutMembers($name, $read->leftOut, $skipped);
                $imported++;
                continue;
            }
            $refusal = $isSealed ? '' : ScheduleIntervalFloor::refusal($cadence, $minimumMinutes);
            if ($refusal !== '') {
                $skipped[] = 'Schedule "' . $name . '" was skipped. ' . $refusal;
                continue;
            }
            self::noteLeftOutMembers($name, $read->leftOut, $skipped);
            $cadence = self::countedFrom($cadence, $here?->startDate, $now);
            $nextDue = $cadence->nextDueUtcAfter($now);

            $saved = $here !== null
                ? $this->scheduleRepository->updateUserSchedule(
                    $here->id,
                    $name,
                    $taskKey,
                    $presetIds,
                    $options,
                    $targetPaths,
                    $cadence,
                    $isSealed && $enabled,
                    $nextDue,
                    TaskOptionHistory::VERSION,
                )
                : $this->scheduleRepository->insertUserSchedule(
                    $name,
                    $taskKey,
                    $presetIds,
                    $options,
                    $targetPaths,
                    $cadence,
                    $isSealed && $enabled,
                    $nextDue,
                );
            $saved->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return Result::databaseFailure('Could not save schedule ' . LogText::name($name) . ': ' . ReaderMessage::of($saved))->withFailureReason(MessageAudience::Reader)->withCause($saved)->withCategory(LogCategory::forClass(self::class));
            }
            if (!$isSealed) {
                self::noteSchedule($switchedOff, $here === null ? Cast::toInt($saved->getValue()) : $here->id, $name, $enabled, $here?->enabled);
            }
            $imported++;
        }

        if ($unknownSystemKeys > 0) {
            $skipped[] = CountFormatter::withNoun($unknownSystemKeys, 'built-in schedule was', 'built-in schedules were')
                . ' skipped, because this version does not have ' . ($unknownSystemKeys === 1 ? 'it.' : 'them.');
        }
        return Result::successWithInt($imported, 'Imported ' . $imported . ' schedule(s).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A days cadence with the start date its days count from: the file's own, else the one the
     * schedule here has, else today, which no run of an imported schedule comes before. A file
     * written before start dates names none.
     */
    private static function countedFrom(ScheduleCadence $cadence, ?string $hereStartDate, \DateTimeImmutable $now): ScheduleCadence
    {
        if ($cadence->intervalUnit !== ScheduleCadence::UNIT_DAYS || $cadence->startDate !== null) {
            return $cadence;
        }

        return $cadence->withStartDate(ScheduleCadence::normalizeStartDate($hereStartDate) ?? $now->format('Y-m-d'));
    }

    /**
     * The paths a schedule row holds without blank ones, or null for a list with an entry that is
     * no path or with blank ones alone. A schedule without its paths runs over more.
     *
     * @return list<string>|null
     */
    private static function targetPaths(mixed $paths): ?array
    {
        if (!is_array($paths)) {
            return null;
        }
        $targetPaths = Cast::toTrimmedNonEmptyStringList($paths);
        $written = array_filter($paths, static fn(mixed $path): bool => !is_string($path) || trim($path) !== '');
        $isReadable = count($targetPaths) === count($written) && ($targetPaths !== [] || $paths === []);

        return $isReadable ? $targetPaths : null;
    }

    /**
     * Names what the lists of a schedule's options came without.
     *
     * @param list<string> $leftOut
     * @param list<string> $skipped
     */
    private static function noteLeftOutMembers(string $name, array $leftOut, array &$skipped): void
    {
        if ($leftOut !== []) {
            $skipped[] = 'Schedule "' . $name . '" was changed. ' . implode(' ', $leftOut);
        }
    }

    /**
     * The presets of these ids in their order, or null when they cannot be read. A schedule
     * whose presets cannot be read gets no answer about its options, so the import goes on and
     * the scheduler reports the refusal when the schedule comes due.
     *
     * @param list<int> $presetIds
     * @return list<TaskPreset>|null
     */
    private function readPresets(string $taskKey, array $presetIds): ?array
    {
        if ($presetIds === []) {
            return [];
        }
        $read = $this->taskPresetRepository->getByIdsOrdered($presetIds, $taskKey)->log($this->resultHandler, __METHOD__);

        return $read->isFailure() ? null : $read->getValue();
    }

    /**
     * "the option Replace Existing Output Files", or "the options A and B", named by their
     * labels in the task's options, or by their keys when the task has no such field.
     *
     * @param non-empty-list<string> $keys
     */
    private static function optionNames(TaskDefinition $definition, array $keys): string
    {
        $fields = LaunchOptionSanitizer::fieldsByKey($definition);
        $names = array_map(static function (string $key) use ($fields): string {
            $label = trim(Cast::toString($fields[$key]['label'] ?? ''));

            return $label !== '' ? $label : $key;
        }, $keys);
        $last = array_pop($names);

        return $names === [] ? 'the option ' . $last : 'the options ' . implode(', ', $names) . (count($names) > 1 ? ',' : '') . ' and ' . $last;
    }

    /**
     * The ids here of the presets a schedule or trigger row names, or why the row cannot be used.
     * A row without one of its presets runs on the task's own defaults, which cover more, and so
     * does one whose list of presets holds an entry that is no reference.
     *
     * @param array<array-key, mixed> $row
     * @return array{ids: list<int>, refusal: string}
     */
    private function presetsOf(array $row, bool $portable, string $taskKey, TaskPresetReferences $references, LeftOutPresets $leftOut): array
    {
        if (!TaskPresetReferences::isReadable($row, $portable)) {
            return ['ids' => [], 'refusal' => 'Its list of presets cannot be read.'];
        }
        $ids = [];
        foreach (TaskPresetReferences::read($row, $portable) as $reference) {
            $label = TaskPresetReferences::label($reference);
            $preset = $references->find($reference, $taskKey);
            $isOfAnotherTask = $preset !== null && $preset->taskKey !== $taskKey;
            if (!$isOfAnotherTask && $leftOut->holds($reference, $taskKey)) {
                return ['ids' => [], 'refusal' => 'Its preset "' . $label . '" of ' . $this->taskLabel($taskKey) . ' was left out.'];
            }
            if ($preset === null) {
                return ['ids' => [], 'refusal' => 'Its preset "' . $label . '" of ' . $this->taskLabel($taskKey) . ' does not exist here.'];
            }
            if ($isOfAnotherTask) {
                return ['ids' => [], 'refusal' => 'Its preset "' . $label . '" belongs to another task.'];
            }
            $ids[] = $preset->id;
        }

        return ['ids' => $ids, 'refusal' => ''];
    }

    /**
     * Turns off every enabled schedule and trigger that uses a preset the file gives other
     * options. It runs before the presets are written, so none of them can start in between.
     *
     * @param list<mixed> $presetRows
     * @return Result<null>
     */
    private function switchOffUsersOfChangedPresets(array $presetRows, ImportSwitchedOff $switchedOff): Result
    {
        $changed = $this->taskPresetRepository->presetIdsTheImportChanges($presetRows)->log($this->resultHandler, __METHOD__);
        if ($changed->isFailure()) {
            return Result::databaseFailure('Task presets could not be read: ' . ReaderMessage::of($changed))->withFailureReason(MessageAudience::Reader)->withCause($changed)->withCategory(LogCategory::forClass(self::class));
        }
        $schedules = $this->scheduleRepository->switchOffUsingPresets($changed->getValue())->log($this->resultHandler, __METHOD__);
        if ($schedules->isFailure()) {
            return Result::databaseFailure('Schedules could not be switched off: ' . ReaderMessage::of($schedules))->withFailureReason(MessageAudience::Reader)->withCause($schedules)->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($schedules->getValue() as $id => $name) {
            $switchedOff->add(ImportSwitchedOff::SCHEDULE, $id, $name, ImportSwitchedOff::REASON_PRESET);
        }
        $triggers = $this->triggerRepository->switchOffUsingPresets($changed->getValue())->log($this->resultHandler, __METHOD__);
        if ($triggers->isFailure()) {
            return Result::databaseFailure('Triggers could not be switched off: ' . ReaderMessage::of($triggers))->withFailureReason(MessageAudience::Reader)->withCause($triggers)->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($triggers->getValue() as $id => $name) {
            $switchedOff->add(ImportSwitchedOff::TRIGGER, $id, $name, ImportSwitchedOff::REASON_PRESET);
        }

        return Result::success('Schedules and triggers of changed presets are off.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Turns off each schedule and trigger of Add Release Group Tags that a file written before the
     * split left adding release group tags it never added: one whose first preset is a preset of
     * the file that had the Add Release Group Tags switch off, and one whose own options in the
     * file did. Its row says why, and Import Complete names it. A row Tabularr turned off before
     * keeps its first sentence.
     *
     * @param array<string, array{fate: string, name: string, twin: string, off: bool, halves: array{groups: bool, services: bool}}> $index
     *        the file's presets, empty when the import left the task presets out, because then
     *        the presets here keep what they had
     * @param array<string, array<string, string>> $rowsOff each kind's rows of the file, by lowercased name, to what switched them off
     * @return Result<null>
     */
    private function turnOffTagRowsThatWouldAddGroups(array $index, array $rowsOff, ImportSwitchedOff $switchedOff): Result
    {
        $category = LogCategory::forClass(self::class);
        $groups = V254TaskCatalogNames::RELEASE_GROUPS;
        $offPresets = [];
        $references = null;
        foreach ($index as $key => $preset) {
            if (!$preset['off']) {
                continue;
            }
            $references ??= $this->presetReferences();
            if ($references->isFailure()) {
                return $references;
            }
            $uid = str_starts_with($key, 'uid:') ? substr($key, 4) : '';
            $here = $references->getValue()->find(['builtin_key' => '', 'uid' => $uid, 'name' => $preset['name']], $groups);
            if ($here !== null && $here->taskKey === $groups) {
                $offPresets[$here->id] = 'its preset "' . $here->presetName . '"';
            }
        }
        if ($offPresets === [] && array_merge(...array_values($rowsOff)) === []) {
            return Result::success('No tag row adds release group tags it did not add.', LogLevel::Debug)->withCategory($category);
        }
        $when = 'when it imported a settings file';
        $schedules = $this->scheduleRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($schedules->isFailure()) {
            return Result::databaseFailure('Schedules could not be read: ' . ReaderMessage::of($schedules))->withFailureReason(MessageAudience::Reader)->withCause($schedules)->withCategory($category);
        }
        foreach ($schedules->getValue() as $schedule) {
            $source = $rowsOff[ImportSwitchedOff::SCHEDULE][mb_strtolower($schedule->scheduleName)] ?? $offPresets[$schedule->presetIds[0] ?? 0] ?? null;
            if ($schedule->isSystem() || $schedule->taskKey !== $groups || $schedule->offReason !== null || $source === null) {
                continue;
            }
            $off = $this->scheduleRepository->turnOffWithReason($schedule->id, V254TaskCatalogNames::offReason($source, $schedule->enabled, $when))->log($this->resultHandler, __METHOD__);
            if ($off->isFailure()) {
                return Result::databaseFailure('A schedule could not be turned off: ' . ReaderMessage::of($off))->withFailureReason(MessageAudience::Reader)->withCause($off)->withCategory($category);
            }
            $switchedOff->add(ImportSwitchedOff::SCHEDULE, $schedule->id, $schedule->scheduleName, ImportSwitchedOff::REASON_ADDS_TAGS);
        }
        $triggers = $this->triggerRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($triggers->isFailure()) {
            return Result::databaseFailure('Triggers could not be read: ' . ReaderMessage::of($triggers))->withFailureReason(MessageAudience::Reader)->withCause($triggers)->withCategory($category);
        }
        foreach ($triggers->getValue() as $trigger) {
            $source = $rowsOff[ImportSwitchedOff::TRIGGER][mb_strtolower($trigger->name)] ?? $offPresets[$trigger->presetIds[0] ?? 0] ?? null;
            if ($trigger->taskKey !== $groups || $trigger->offReason !== null || $source === null) {
                continue;
            }
            $off = $this->triggerRepository->turnOffWithReason($trigger->id, V254TaskCatalogNames::offReason($source, $trigger->isEnabled, $when))->log($this->resultHandler, __METHOD__);
            if ($off->isFailure()) {
                return Result::databaseFailure('A trigger could not be turned off: ' . ReaderMessage::of($off))->withFailureReason(MessageAudience::Reader)->withCause($off)->withCategory($category);
            }
            $switchedOff->add(ImportSwitchedOff::TRIGGER, $trigger->id, $trigger->name, ImportSwitchedOff::REASON_ADDS_TAGS);
        }

        return Result::success('Tag rows that would add release group tags are off.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The user schedules here by lowercased name, in id order. A name may repeat, so each file
     * row claims one.
     *
     * @return Result<array<string, list<Schedule>>>
     */
    private function userSchedulesByName(): Result
    {
        $all = $this->scheduleRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($all->isFailure()) {
            return Result::databaseFailure('Schedules could not be read: ' . ReaderMessage::of($all))->withFailureReason(MessageAudience::Reader)->withCause($all)->withCategory(LogCategory::forClass(self::class));
        }
        $byId = [];
        foreach ($all->getValue() as $schedule) {
            if (!$schedule->isSystem()) {
                $byId[$schedule->id] = $schedule;
            }
        }
        ksort($byId);
        $byName = [];
        foreach ($byId as $schedule) {
            $byName[strtolower(trim($schedule->scheduleName))][] = $schedule;
        }

        /** @var Result<array<string, list<Schedule>>> $result */
        $result = Result::successWithArray($byName, 'User schedules indexed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Takes the schedule a file row names out of `$unclaimed`: one that already does what the
     * row says, else the first of that name.
     *
     * @param array<string, list<Schedule>> $unclaimed
     * @param \Closure(Schedule): bool $does
     */
    private static function claim(array &$unclaimed, string $name, \Closure $does): ?Schedule
    {
        $key = strtolower($name);
        $candidates = $unclaimed[$key] ?? [];
        if ($candidates === []) {
            return null;
        }
        $index = array_find_key($candidates, $does) ?? 0;
        $claimed = $candidates[$index];
        unset($candidates[$index]);
        $unclaimed[$key] = array_values($candidates);

        return $claimed;
    }

    /**
     * Keeps a schedule the file does not change as it is here, or turns it off when the file
     * holds it off.
     *
     * @return Result<null>
     */
    private function keepOrTurnOff(Schedule $here, bool $fileEnabled, ImportSwitchedOff $switchedOff): Result
    {
        if ($fileEnabled || !$here->enabled) {
            return Result::success();
        }
        $off = $this->scheduleRepository->setEnabled($here->id, false)->log($this->resultHandler, __METHOD__);
        if ($off->isFailure()) {
            return Result::databaseFailure('Could not save schedule ' . LogText::name($here->scheduleName) . ': ' . ReaderMessage::of($off))->withFailureReason(MessageAudience::Reader)->withCause($off)->withCategory(LogCategory::forClass(self::class));
        }
        self::noteSchedule($switchedOff, $here->id, $here->scheduleName, false, true);

        return Result::success();
    }

    /** Lists a schedule the import left off. `$wasOn` is null for a new one. */
    private static function noteSchedule(ImportSwitchedOff $switchedOff, int $id, string $name, bool $fileEnabled, ?bool $wasOn): void
    {
        $reason = ImportSwitchedOff::scheduleReason($fileEnabled, $wasOn);
        if ($reason !== null) {
            $switchedOff->add(ImportSwitchedOff::SCHEDULE, $id, $name, $reason);
        }
    }

    // Triggers

    /**
     * Triggers travel by name with their uid, source, task key and {@see TaskPresetReferences}
     * references. The uid is part of the webhook URL another app holds, so an import keeps it,
     * and `connection` is the connection Setup made the trigger for.
     * The token stays on this installation, because it authorizes this installation.
     *
     * @return Result<list<array<string, mixed>>>
     */
    private function exportTriggers(): Result
    {
        $triggers = $this->triggerRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($triggers->isFailure()) {
            return Result::databaseFailure('Triggers could not be read: ' . ReaderMessage::of($triggers))->withFailureReason(MessageAudience::Reader)->withCause($triggers)->withCategory(LogCategory::forClass(self::class));
        }
        $references = $this->presetReferences();
        if ($references->isFailure()) {
            return $references;
        }

        $rows = [];
        /** @var Trigger $trigger */
        foreach ($triggers->getValue() as $trigger) {
            $rows[] = [
                'uid'          => $trigger->uid,
                'name'         => $trigger->name,
                'source'       => $trigger->source,
                'task_key'     => $trigger->taskKey,
                'presets'      => $references->getValue()->export($trigger->presetIds),
                'connection'   => $trigger->connectionKey,
                'options_version' => $trigger->optionsVersion ?? TaskOptionHistory::VERSION,
                ...self::generatedNameFields($trigger->generatedName),
            ];
        }

        /** @var Result<list<array<string, mixed>>> $result */
        $result = Result::successWithArray($rows, 'Exported ' . count($rows) . ' trigger(s).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Upserts triggers on their name and keeps each one's uid, which another app's webhook
     * URL holds.
     *
     * A trigger this installation has by name keeps its own uid. A new one takes the file's uid
     * when no trigger here holds it, and a new one otherwise or when the file predates uids.
     * Every trigger whose URL differs from the file's lands in `$changedUrls`, so the report names
     * the URL to paste, and Settings, Triggers shows the old one until the new one is copied. A new trigger arrives disabled
     * with no token, and an existing one keeps its token. It keeps its enabled state too, unless
     * a plain file gives it another source, task, or presets. A trigger
     * whose task, preset or source this installation lacks is skipped and named in `$skipped`. A
     * trigger of a file older than {@see TASK_DEFAULTS_VERSION}, which `$beforeTaskDefaults` says,
     * takes its presets through {@see withOldDefaultsPreset()}.
     *
     * @param array<int|string, mixed> $rows
     * @param list<string> $skipped
     * @param list<array{name:string, old_path:string, new_path:string}> $changedUrls
     * @return Result<int>
     */
    private function importTriggers(array $rows, bool $portable, bool $beforeTaskDefaults, bool $isSealed, LeftOutPresets $leftOut, ImportSwitchedOff $switchedOff, array &$skipped, array &$changedUrls): Result
    {
        $references = $this->presetReferences();
        if ($references->isFailure()) {
            return $references;
        }

        $imported = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim(Cast::toString($row['name'] ?? ''));
            $source = trim(Cast::toString($row['source'] ?? ''));
            $taskKey = trim(Cast::toString($row['task_key'] ?? ''));
            $connectionKey = trim(Cast::toString($row['connection'] ?? ''));
            // A name Tabularr made for the trigger in the file, under the task's name then, reads
            // with the task's name here.
            $label = $this->taskRegistry->get($taskKey)?->getLabel() ?? '';
            $generated = array_key_exists('name_kind', $row)
                ? GeneratedName::fromStored($row['name_kind'], $row['name_prefix'] ?? '', $row['name_suffix'] ?? '')
                : ($label === '' ? null : GeneratedName::ofTrigger($name, Trigger::offeredSourceLabels($source), GeneratedName::labelsOf($taskKey, $label)));
            if ($generated !== null && $label !== '') {
                $name = $generated->draw($label);
            }
            if ($name === '') {
                continue;
            }
            $fileUid = Cast::toString($row['uid'] ?? '');
            $fileUid = TriggerUid::isValid($fileUid) ? $fileUid : '';
            // A file older than uids names the trigger by the row number its URL held.
            $fileId = Cast::toInt($row['id'] ?? 0);
            $oldSegment = $fileUid !== '' ? $fileUid : ($fileId > 0 ? (string) $fileId : '');

            $presets = $this->presetsOf($row, $portable, $taskKey, $references->getValue(), $leftOut);
            if ($presets['refusal'] !== '') {
                $skipped[] = 'Trigger "' . $name . '" was skipped. ' . $presets['refusal'];
                continue;
            }
            $presetIds = $presets['ids'];
            if ($beforeTaskDefaults) {
                $given = $this->withOldDefaultsPreset($taskKey, $presetIds);
                if ($given->isFailure()) {
                    return Result::databaseFailure('Could not give trigger ' . LogText::name($name) . ' its preset: ' . ReaderMessage::of($given))->withFailureReason(MessageAudience::Reader)->withCause($given)->withCategory(LogCategory::forClass(self::class));
                }
                $presetIds = Cast::toUniquePositiveIntList($given->getValue());
            }

            $existingId = $this->triggerRepository->findIdByName($name)->log($this->resultHandler, __METHOD__);
            if ($existingId->isFailure()) {
                return Result::databaseFailure('Could not look up trigger ' . LogText::name($name) . ': ' . ReaderMessage::of($existingId))->withFailureReason(MessageAudience::Reader)->withCause($existingId)->withCategory(LogCategory::forClass(self::class));
            }
            $uid = $existingId->getValue() > 0 || $fileUid === '' || !$this->triggerRepository->getByUid($fileUid)->isFileNotFoundFailure() ? '' : $fileUid;
            $saved = $this->saveImportedTrigger($existingId->getValue(), $uid, $name, $source, $taskKey, $presetIds, $connectionKey, $isSealed, $switchedOff);
            if ($saved->isInvalidArgumentFailure()) {
                $skipped[] = 'Trigger "' . $name . '" was skipped. ' . ReaderMessage::of($saved);
                continue;
            }
            if ($saved->isFailure()) {
                return Result::databaseFailure('Could not save trigger ' . LogText::name($name) . ': ' . ReaderMessage::of($saved))->withFailureReason(MessageAudience::Reader)->withCause($saved)->withCategory(LogCategory::forClass(self::class));
            }
            $imported++;
            // A trigger of a task that a trigger can no longer start is imported, because a person
            // made it, but it stays off whatever the file says, as the repository keeps it.
            $taskRefusal = $this->taskRegistry->get($taskKey)?->triggerRefusal();
            if ($taskRefusal !== null) {
                $skipped[] = 'Trigger "' . $name . '" was imported turned off. ' . $taskRefusal;
            }
            $id = $existingId->getValue() > 0 ? $existingId->getValue() : Cast::toInt($saved->getValue());
            $stored = $this->triggerRepository->getById($id)->log($this->resultHandler, __METHOD__);
            // A trigger here by name that the file names no URL for changed no URL anybody holds.
            // A twin of a trigger of Add Locking Tags is new, so no program holds a URL of it to change.
            if ($stored->isFailure() || $stored->getValue()->uid === $fileUid || ($oldSegment === '' && $existingId->getValue() > 0) || ($row[V254TaskCatalogNames::FILE_TWIN] ?? false) === true) {
                continue;
            }
            $changedUrls[] = [
                'name'     => $name,
                'old_path' => $oldSegment === '' ? '' : TriggerHookPath::named($oldSegment, $name),
                'new_path' => TriggerHookPath::named($stored->getValue()->uid, $name),
            ];
            if ($oldSegment !== '') {
                $this->triggerRepository->retireHookPath($id, TriggerHookPath::of($oldSegment))->log($this->resultHandler, __METHOD__);
            }
        }

        return Result::successWithInt($imported, 'Imported ' . $imported . ' trigger(s).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Updates the trigger at `$existingId`, or creates one with `$uid`, where '' takes a new
     * one. The file's connection goes to a trigger that has none, while no other
     * trigger here is Setup's for it. From a plain file, a trigger whose source, task, or presets
     * change is switched off in the same write.
     *
     * @param list<int> $presetIds
     * @return Result<mixed> the new trigger's id when one was created
     */
    private function saveImportedTrigger(int $existingId, string $uid, string $name, string $source, string $taskKey, array $presetIds, string $connectionKey, bool $isSealed, ImportSwitchedOff $switchedOff): Result
    {
        $free = null;
        if ($connectionKey !== '') {
            $held = $this->triggerRepository->findByConnectionKey($connectionKey)->log($this->resultHandler, __METHOD__);
            if ($held->isFailure()) {
                return Result::databaseFailure(ReaderMessage::of($held))->withFailureReason(MessageAudience::Reader)->withCause($held)->withCategory(LogCategory::forClass(self::class));
            }
            $free = $held->getValue() === null ? $connectionKey : null;
        }
        if ($existingId < 1) {
            $created = $this->triggerRepository->create($name, $source, $taskKey, $presetIds, null, false, $uid, $free)->log($this->resultHandler, __METHOD__);
            if (!$isSealed && $created->isSuccess()) {
                $switchedOff->add(ImportSwitchedOff::TRIGGER, $created->getValue(), $name, ImportSwitchedOff::REASON_NEW);
            }
            return $created;
        }
        $existing = $this->triggerRepository->getById($existingId)->log($this->resultHandler, __METHOD__);
        if ($existing->isFailure()) {
            return Result::databaseFailure(ReaderMessage::of($existing))->withFailureReason(MessageAudience::Reader)->withCause($existing)->withCategory(LogCategory::forClass(self::class));
        }

        $here = $existing->getValue();
        $changes = $here->source !== $source || $here->taskKey !== $taskKey || $here->presetIds !== $presetIds;
        $updated = $this->triggerRepository
            ->update($existingId, $name, $source, $taskKey, $presetIds, $here->tokenId, $changes && !$isSealed)
            ->log($this->resultHandler, __METHOD__);
        if ($updated->isSuccess() && $changes && !$isSealed && $here->isEnabled) {
            $switchedOff->add(ImportSwitchedOff::TRIGGER, $existingId, $name, ImportSwitchedOff::REASON_CHANGED);
        }
        if ($updated->isFailure() || $free === null || $existing->getValue()->connectionKey !== null) {
            return $updated;
        }

        return $this->triggerRepository->setConnectionKey($existingId, $free)->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<TaskPresetReferences> */
    private function presetReferences(): Result
    {
        $presets = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($presets->isFailure()) {
            return Result::databaseFailure('Task presets could not be read: ' . ReaderMessage::of($presets))->withFailureReason(MessageAudience::Reader)->withCause($presets)->withCategory(LogCategory::forClass(self::class));
        }

        $replaced = [];
        foreach ($this->taskRegistry->all() as $definition) {
            foreach ($definition->getBuiltInPresets() as $preset) {
                foreach ($preset->replacedStoredKeys() as $old) {
                    $replaced[$old] = $preset->storedKey();
                }
            }
        }

        return Result::successWithObject(TaskPresetReferences::of($presets->getValue(), $replaced), 'Task presets indexed.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** The task's name in a restore report line. */
    private function taskLabel(string $taskKey): string
    {
        $label = $this->taskRegistry->labelFor($taskKey);
        return $label !== '' ? $label : 'an unavailable task';
    }
}
