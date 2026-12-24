<?php

declare(strict_types=1);

namespace App\Config;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\Json;

/**
 * The single authority for where the app keeps its user data, which is the data root.
 *
 * The layout inside the root is fixed, following the Plex and Servarr model: config.json at
 * the top, with `databases/`, `logs/`, `backups/`, `temp/`, `transcode/`, `runtime/` and the
 * hand-filled `tasks/` beneath it, so one path describes an install fully and the program files stay
 * replaceable. Trash is deliberately not part of the root. It must live on the media
 * filesystem, because a trash move is a same-device rename, so it stays unset until the
 * user configures `trash_dir`.
 *
 * The resolution order has two arms, memoized for the process lifetime, because every
 * consumer is boot-only and changing the root requires a restart by design.
 *
 * The `TABULARR_DATA_DIR` environment variable is the explicit override, for an install that keeps
 * user data on another volume, and it is what a service wrapper or a Docker image sets.
 *
 * `<app root>/data` is the default, and the point of this class. A stock install stores its
 * data in one directory beside the program files, with nothing configured, nothing exported
 * and nothing to remember. macOS is the exception. Its program lives in a Homebrew keg or an
 * app bundle that an upgrade replaces whole, so its default is
 * `~/Library/Application Support/Tabularr`, where a Mac app keeps its data.
 *
 * There is no third arm and no legacy mode. The config file's location is derived from the
 * root and never the other way around. A config.json left in the program tree is only ever
 * a seed for a root that does not exist yet, through {@see seedTemplatePath()}, and never a
 * live config.
 *
 * It is deliberately dependency-free and uses native PHP alone, because
 * {@see \App\Core\Logging\BootError} consults it before the container, or even Config,
 * exists. It is static with a private constructor, like {@see \App\Core\DevDatabaseOverride},
 * so it can run pre-container without becoming an injectable service.
 */
final class AppDataRoot
{
    /** The environment variable that pins the data root explicitly. */
    public const string ENV_VAR = 'TABULARR_DATA_DIR';

    /** The root's folder name when it sits beside the program files. */
    public const string FOLDER_NAME = 'data';

    /** The macOS default under the user's home, the same for the Homebrew and the app route. */
    public const string MACOS_HOME_PATH = 'Library/Application Support/Tabularr';

    /**
     * The folders of the root the user fills by hand, {@see tasksDir()} and
     * {@see scriptsDir()}. Boot creates each one empty so the path a page shows exists, and
     * that is the only write the app makes in them.
     */
    public const array HAND_FILLED_FOLDERS = [self::TASKS_FOLDER, self::SCRIPTS_FOLDER];

    /** The folder of {@see tasksDir()}, named apart so its path never reads as the tasks topic. */
    private const string TASKS_FOLDER = 'tasks';

    /** The folder of {@see scriptsDir()}. */
    private const string SCRIPTS_FOLDER = 'scripts';

    // The names of the files and folders Tabularr writes in its data root. Every writer takes its
    // name from one of these constants, and NAMES below lists each of them by the folder it is
    // written in. A name with a part in braces is a pattern, which name() fills in.

    public const string CONFIG_FILE = 'config.json';
    public const string CLAIM_CODE_FILE = 'claim-code.txt';
    public const string LIBRARIES_AND_CONNECTIONS_FILE = 'libraries-and-connections.json';
    public const string CONFIG_RESTORED_FILE = 'config.restored-from-backup.json';
    public const string CONFIG_BEFORE_ONE_STORE_FILE = 'config.before-one-store.json';
    public const string WRITE_PROBE_PREFIX = '.write-probe-';
    public const string LOCK_SUFFIX = '.lock';

    public const string DATABASES_FOLDER = 'databases';
    public const string LOGS_FOLDER = 'logs';
    public const string BACKUPS_FOLDER = 'backups';
    public const string LIBRARY_LISTS_FOLDER = 'library-lists';
    public const string EXPORTS_FOLDER = 'exports';
    public const string WATCH_HISTORY_FOLDER = 'watch-history';
    public const string CACHE_FOLDER = 'cache';
    public const string TEMP_FOLDER = 'temp';
    public const string TRANSCODE_FOLDER = 'transcode';
    public const string RUNTIME_FOLDER = 'runtime';
    public const string SUPPORT_FOLDER = 'support';
    public const string TOOLS_FOLDER = 'tools';

    public const string MAIN_DATABASE = 'tabularr.db';
    public const string RUNTIME_DATABASE = 'runtime.db';

    public const string ARTWORK_FOLDER = 'artwork';
    public const string ICONS_FOLDER = 'icons';
    public const string ONLINE_PRESETS_CACHE = 'online-presets.json';

    public const string WATCH_HISTORY_WRITTEN = 'written-{hex:16}-{hex:16}.jsonl';
    public const string WATCH_HISTORY_SAVE_PREFIX = 'watch-history-';
    public const string WATCH_HISTORY_LAST_SAVE = 'last-save-name.txt';

    public const string BACKUP_WORKING_FOLDER = '.backup-working';
    public const string PRE_UPDATE_BACKUP_PREFIX = 'pre_update_';
    public const string PRE_UPDATE_SETTINGS_SUFFIX = '.config.json';

    public const string SCRATCH_FOLDER_PREFIX = 'scratch-';
    public const string SCAN_LANES_FOLDER_PREFIX = 'scan-enrich-lanes-';

    public const string HLS_FOLDER = 'hls';
    public const string HLS_LIMIT_FILE = '.hls.limit';

    public const string TOOL_STAGING_FOLDER = '.staging';
    public const string TOOL_DOWNLOADS_FOLDER = '.downloads';
    public const string OCR_MODELS_FOLDER = 'tessdata';
    public const string TOOL_RECORD_FILE = '.installed.json';

    public const string CADDYFILE = 'Caddyfile';
    public const string ADMIN_SOCKET = 'admin.sock';
    public const string MERCURE_HISTORY = 'mercure-history.db';
    public const string EARLIER_HUB_HISTORY = 'earlier-hub-history.txt';
    public const string BOOT_ERROR_LOG = 'boot-error.log';
    public const string BOOT_BANNER_PID = 'boot-banner.pid';
    public const string MIGRATE_LOG = 'migrate.log';
    public const string WORKER_BOOTSTRAP_LOG = 'worker-bootstrap.log';
    public const string BACKGROUND_RUNNER_LOG = 'background-runner.log';
    public const string EMBEDDED_TEXT_LOG = 'embedded-text-extract.log';
    public const string NOTIFICATION_WORKER_LOG = 'notification-worker.log';
    public const string SCRIPT_TASK_PROBE_LOG = 'script-task-probe.log';
    public const string SCRIPT_TASK_PROBE_LOCK = 'script-task-probe.lock';
    public const string SCRIPT_TASK_PROBE_REQUEST = 'script-task-probe.request';
    public const string SETUP_WEBHOOK_JOB_LOG = 'setup-webhook-job.log';
    public const string SETUP_WEBHOOK_JOB_FILE = 'setup-webhooks-{lower}.json';
    public const string WAVEFORM_READ_LOG = 'waveform-read.log';
    public const string BACKGROUND_RESTORE_FILE = 'background-restore.json';
    public const string BACKGROUND_RESTORE_LOCK = 'background-restore.lock';
    public const string BACKGROUND_RESTORE_CLAIM = 'background-restore.claim';
    public const string BACKGROUND_RESTORE_LOG = 'background-restore.log';
    public const string RESTORE_REPORT = 'restore-report.json';
    public const string POWER_INTENT = 'power-intent';
    public const string STOP_RECORD = 'stop-requested';
    public const string PORT_CHANGED = 'port-changed.json';
    public const string MIGRATION_LOCK = 'migration.lock';
    public const string MIGRATION_STATE = 'migration-state.json';
    public const string MIGRATION_RUNNER_STARTED = 'migration-runner.started';
    public const string DATABASE_DAMAGE = 'database-damage.json';
    public const string DATABASE_EPOCH = 'database-epoch';
    public const string DATABASE_OPENED = 'database-opened';
    public const string DATABASE_RECOVERY_LOCK = 'database-recovery.lock';
    public const string DATABASE_COMPACTION_LOCK = 'database-compaction.lock';

    /** Which database the holder of {@see DATABASE_COMPACTION_LOCK} compacts now, beside it because Windows lets nobody read a locked file. */
    public const string DATABASE_COMPACTION_STATE = 'database-compaction.json';
    public const string IN_PLACE_EDIT_LOCK = 'in-place-edit.lock';
    public const string DATABASE_RECOVERY_FORM = 'database-recovery-form';
    public const string DATABASE_RECOVERY_CODE = 'database-recovery-code';
    public const string DATABASE_RECOVERY_ATTEMPTS = 'database-recovery-attempts';
    public const string DATABASE_RECOVERY_ACCOUNT = 'database-recovery-account';
    public const string NEW_DATABASE_CONSENT = 'new-database-consent';
    public const string DIRECTORY_SIZES = 'directory-sizes.json';
    public const string PROCESS_TABLE = 'process-table.json';
    public const string TOOL_IDENTITY = 'tool-identity.json';
    public const string WEB_ACTIVITY_STAMP = 'web-activity.stamp';
    public const string RUNNER_RELEASE_REQUEST = 'runner-release.request';
    public const string RUNNER_FIRST_START = 'runner-first-start.json';
    public const string RUNNER_LAUNCH = 'runner-launch.json';
    public const string BACKGROUND_TASK_TURNS = 'background-task-turns.json';
    public const string KNOWN_BROWSER_KEY = 'known-browser.key';
    public const string LOGIN_FORM_KEY = 'login-form.key';
    public const string API_TOKEN_FINGERPRINT_KEY = 'api-token-fingerprint.key';
    public const string ADDRESS_CHECK_KEY = 'address-check.key';
    public const string DOWNLOAD_TICKET_KEY = 'download-ticket.key';
    public const string PRESET_SOURCE_KEY = 'preset-source-key';
    public const string PLEX_PROVIDER_KEY = 'plex-provider.json';
    public const string PLEX_PROVIDER_ACTIVITY = 'plex-provider-activity.json';
    public const string PLEX_PROVIDER_HOSTS = 'plex-provider-hosts.json';
    public const string THIS_MACHINE_NAMES = 'this-machine-names.json';
    public const string UNCONFIRMED_WEBHOOK_SAVES = 'webhook-saves-unconfirmed.json';
    public const string ONLINE_PRESETS_LOCK = 'online-presets.lock';
    public const string LOOPBACK_RELAY = 'loopback-relay.json';
    public const string PLAIN_HTTP_VISITOR = 'plain-http-visitor.json';
    public const string REFUSED_HOST_NAMES = 'refused-host-names.json';
    public const string UNTRUSTED_PROXY = 'untrusted-proxy.json';
    public const string CHANGED_FOLDER_SCAN_LOCK = 'changed-folder-scan.lock';
    public const string WEBHOOK_PORT_MOVE_LOCK = 'webhook-port-move.lock';
    public const string CLI_VIEWER_LOCK = 'cli-viewer.lock';
    public const string NOTIFICATIONS_LOCK = 'notifications.lock';
    public const string MEDIA_LOCATION_MOVE = 'media-location-move.json';
    public const string BACKUP_RUN_LOCK = 'backup-run.lock';
    public const string RESTORE_LOCK = 'restore.lock';
    public const string POSTER_FETCH_LOCK = 'poster-fetch.lock';
    public const string LIBRARY_DRAW_LOCK = 'library-draw.lock';
    public const string LIBRARY_EDIT_LOCK = 'library-edit.lock';
    public const string LIBRARY_DRAW_HOLDER = 'library-draw.holder';
    public const string LIBRARY_DRAW_DROPPED = 'library-draw.dropped';
    public const string FOLDER_COUNT_LOCK = 'folder-count-{number}.lock';
    public const string TASK_DEFINITIONS_CACHE = 'task-definitions-{hex:12}.ser';
    public const string DETACHED_SPAWN_SCRIPT = 'detached-spawn-{hex:16}.ps1';
    public const string SPOKEN_LANGUAGE_PREFIX = 'spoken-language-';
    public const string STARTUP_ISSUE = 'startup-issue.txt';

    public const string BACKGROUND_LOGS_FOLDER = 'background';
    public const string TASK_WORKER_LOGS_FOLDER = 'task-worker';
    public const string LIVE_LOGS_FOLDER = 'live';
    public const string LAUNCH_LATCHES_FOLDER = 'launch-latches';
    public const string PACING_FOLDER = 'pacing';
    public const string SILENT_SHARES_FOLDER = 'silent-shares';
    public const string PHP_FOLDER = 'php';
    public const string SESSIONS_FOLDER = 'sessions';
    public const string STARTUP_FOLDER = 'startup';
    public const string RECEIVED_SUBTITLES_FOLDER = 'subtitle-received';
    public const string EMBEDDED_TEXT_FOLDER = 'embedded-text';
    public const string UPDATES_FOLDER = 'updates';
    public const string CADDY_FOLDER = 'caddy';
    public const string TITLE_SORTS_FOLDER = 'title-sorts';
    public const string SERIES_WRITERS_FOLDER = 'series-writers';
    public const string MEDIA_SERVER_OWED_FOLDER = 'media-server-owed';
    public const string NFO_READS_OWED_FOLDER = 'nfo-reads-owed';
    public const string WATCH_HISTORY_OWED_FOLDER = 'watch-history-owed';
    public const string POSTER_SAVES_OWED_FOLDER = 'poster-saves-owed';
    public const string DOWNLOAD_TICKETS_USED_FOLDER = 'download-tickets-used';
    public const string METADATA_PROVIDER_TURNS_FOLDER = 'metadata-provider-turns';
    public const string SCAN_WALKS_FOLDER = 'scan-walks';
    public const string SHARED_SETS_FOLDER = 'shared-sets';
    public const string ADDRESS_CHECK_RECEIPTS_FOLDER = 'address-check-receipts';
    public const string WAVEFORM_LOCKS_FOLDER = 'waveform-locks';
    public const string WAVEFORM_READS_FOLDER = 'waveform-reads';
    public const string PAGE_READS_FOLDER = 'page-reads';

    /** The headers of the MKVs that are edited where they stand, which {@see \App\MediaProcessing\Pipeline\Services\KeptHeaderFiles} keeps. */
    public const string MKV_EDITS_FOLDER = 'mkv-edits';
    public const string HELD_CALLS_FOLDER = 'held-calls';

    /** The file in {@see HELD_CALLS_FOLDER} that keeps room on the disk for calls. */
    public const string HELD_CALLS_ROOM = 'room';
    public const string REFUSED_SHARE_SCANS_FOLDER = 'refused-share-scans';

    public const string PHP_INI = 'php.ini';
    public const string TRUSTED_ROOTS = 'trusted-roots.pem';
    public const string SERVED_MARK = 'served';
    public const string TRAY_UPDATE_FOLDER = 'tray';
    public const string TRAY_UPDATE_REQUEST = 'request.txt';
    public const string ROOT_UPDATE_REQUEST = 'root-update-request';
    public const string UPDATE_DOWNLOAD_PREFIX = 'Tabularr-';
    public const string UPDATE_OUTCOME_PREFIX = 'setup-outcome-';
    public const string UPDATE_SETUP_LOG = 'setup.log';
    public const string UPDATE_MAC_APP_LOG = 'update-app.log';
    public const string UPDATE_MAC_APP_RUN = 'update-app.run';

    /** The file a Windows spawn writes its child's output to beside the child's log, which it then adds to the log. */
    public const string SPAWN_OUTPUT_SUFFIX = '.{hex:16}.part';

    /** The files the embedded subtitle text queue keeps in its folder. */
    public const string EMBEDDED_TEXT_QUEUE_LOCK = '.queue-lock';
    public const string EMBEDDED_TEXT_WORKER_LOCK = '.worker-{number}.lock';
    public const string EMBEDDED_TEXT_WORKER_RESERVED = '.worker-{number}.reserved';

    /** The folders of the runtime folder that the two processes the background runner replaced wrote in. */
    public const string RETIRED_SCHEDULER_FOLDER = 'scheduler';
    public const string RETIRED_WATCHER_FOLDER = 'watcher';

    /** The logs of the log folder that the two processes the background runner replaced wrote. */
    public const array RETIRED_LOGS = ['scheduler.log', 'library-watcher.log'];

    /** The backups Tabularr makes: a backup, the copy a restore makes first, and the copy and the settings before an update. */
    private const array BACKUP_FILES = [
        '(backup|pre_restore)_v{version}_{number:8}_{number:6}[_{number}].db',
        self::PRE_UPDATE_BACKUP_PREFIX . 'v{version}_from_v{number}_{number:8}_{number:6}[_{number}].db',
        self::PRE_UPDATE_BACKUP_PREFIX . 'v{version}_from_v{number}_{number:8}_{number:6}' . self::PRE_UPDATE_SETTINGS_SUFFIX,
    ];

    /** What a backup's compression and its SQLite copy add to a backup's name. */
    private const array BACKUP_SIBLINGS = ['[.gz][.{hex:8}.tmp][-(wal|shm|journal)]'];

    /**
     * Every file and folder Tabularr writes in its data root, by the kind of folder it is written
     * in, so that deleting the data deletes everything Tabularr wrote and nothing else.
     *
     * Each kind has these entries, and each is optional.
     *
     * - `files`: the name of each file, or the pattern of its name.
     * - `siblings`: what a writer adds to any file name of the kind, such as a temporary copy's
     *   ending, each a pattern.
     * - `folders`: each folder with the kind of folder it is. A folder named in full is Tabularr's by
     *   its name alone, so the deletion follows it when an administrator made it a link. A folder
     *   named by a pattern is not followed.
     * - `alone`: whether only Tabularr gives a file of the kind its name, so the deletion deletes
     *   such a file also in a folder that another program may use.
     * - `needs`: the file that makes a folder of the kind Tabularr's when it is a link Setup did not
     *   close.
     * - `record`: the file without which a folder of the kind is not Tabularr's.
     * - `logs`: the kind holds the logs that {@see \App\Core\Logging\LogOrigin} names and those of
     *   {@see RETIRED_LOGS}, which are told from another program's logs by their first line.
     *
     * A pattern names its varying parts in braces: `{number}` is one or more digits, `{number:N}`
     * N digits and `{number:A-B}` A to B of them, `{hex}` lower-case hex digits and `{hex:N}` N of
     * them, `{name}` letters, digits, dots, dashes, and underscores, `{word}` a lower-case word as a
     * tool package names itself, `{numbers}` digits and dashes, and `{any}` anything at all. A part
     * in square brackets may be left out, a choice is written `(a|b)`, and a backslash makes the
     * character after it plain, as `\[` is a square bracket in the name. The Windows deletion
     * script holds the same list, which `php tools/data-root-names.php` writes into it.
     *
     * @var array<string, array{files?: list<string>, siblings?: list<string>, folders?: array<string, string>, alone?: true, needs?: string, record?: string, logs?: true}>
     */
    public const array NAMES = [
        'root' => [
            'files' => [
                self::CONFIG_FILE . '[' . self::LOCK_SUFFIX . '|.{number}.tmp]', self::CONFIG_RESTORED_FILE, self::CONFIG_BEFORE_ONE_STORE_FILE,
                self::LIBRARIES_AND_CONNECTIONS_FILE . '[' . self::LOCK_SUFFIX . '|.{number}.tmp]', self::CLAIM_CODE_FILE,
            ],
            'folders' => [
                self::DATABASES_FOLDER => 'database', self::LOGS_FOLDER => 'log', self::BACKUPS_FOLDER => 'backup',
                self::LIBRARY_LISTS_FOLDER => 'lists', self::EXPORTS_FOLDER => 'exports', self::WATCH_HISTORY_FOLDER => 'watched',
                self::CACHE_FOLDER => 'cache', self::TEMP_FOLDER => 'temp', self::TRANSCODE_FOLDER => 'transcode',
                self::RUNTIME_FOLDER => 'runtime', self::SUPPORT_FOLDER => 'support', self::TOOLS_FOLDER => 'tools',
                self::TASKS_FOLDER => 'empty', self::SCRIPTS_FOLDER => 'empty',
                // The account's own folders on Linux, where the data root is its home and the Caddy
                // inside the server keeps its settings and its data, and in the container, whose
                // XDG_CONFIG_HOME and XDG_DATA_HOME name them.
                '.config' => 'homeconfig', '.local' => 'homelocal',
            ],
        ],
        // The folders the user fills by hand, where the app makes the folder and writes nothing.
        'empty' => [],
        // Whatever a tool's archive unpacked.
        'tree' => ['files' => ['{any}'], 'folders' => ['{any}' => 'tree']],
        'database' => [
            'files' => ['(' . self::MAIN_DATABASE . '|' . self::RUNTIME_DATABASE . ')'],
            'siblings' => [
                '-(wal|shm|journal)', self::LOCK_SUFFIX, '.swap.lock', '.swap-journal[.tmp]', '.restored.lock', '.staging.lock',
                '.restored-(config|serving|report)[.{name}]', '.pending-restore[-(config|serving|report)][.{name}][-(wal|shm|journal)]',
                '.(swap|restore)-{hex:12}[.tmp][-(wal|shm|journal)]', '.set-aside-{number:8}-{number:6}[-{number}][-(wal|shm)]',
            ],
            'folders' => [self::BACKUP_WORKING_FOLDER => 'backupwork'],
            'alone' => true,
            'needs' => self::MAIN_DATABASE,
        ],
        'log' => ['logs' => true, 'alone' => true],
        'backup' => ['files' => self::BACKUP_FILES, 'siblings' => self::BACKUP_SIBLINGS, 'alone' => true],
        // Where a backup is made beside the database before it moves to the backup folder: a copy
        // that waits there, and a run folder of each backup that runs.
        'backupwork' => ['files' => self::BACKUP_FILES, 'siblings' => self::BACKUP_SIBLINGS, 'folders' => ['{hex:12}' => 'backuprun'], 'alone' => true],
        'backuprun' => ['files' => self::BACKUP_FILES, 'siblings' => self::BACKUP_SIBLINGS],
        'lists' => [
            'files' => ['.library-list-partial-{hex:8}' . self::LOCK_SUFFIX],
            'folders' => ['(library-list-{number:8}-{number:6}[-{number}]|.library-list-partial-{hex:8})' => 'list'],
            'alone' => true,
        ],
        'list' => ['files' => ['(radarr|sonarr|lidarr)-list.json', 'export.json', 'tabularr-titles-{numbers}.csv', 'tabularr-files-{numbers}.csv[.gz]']],
        'watched' => [
            'files' => [self::WATCH_HISTORY_WRITTEN, self::WATCH_HISTORY_LAST_SAVE],
            'folders' => [self::WATCH_HISTORY_SAVE_PREFIX . '{number:8}-{number:6}[-{number:1-3}]' => 'watchsave'],
            'alone' => true,
        ],
        'watchsave' => ['files' => ['manifest.json', 'marks.jsonl.gz', 'preview.json']],
        'exports' => ['files' => ['media-table-{number}.csv[.{name}.tmp]'], 'alone' => true],
        'cache' => ['files' => [self::ONLINE_PRESETS_CACHE], 'folders' => [self::ARTWORK_FOLDER => 'images', self::ICONS_FOLDER => 'images']],
        'images' => ['files' => ['{name}.(cache|miss|tmp|probe|probing|up|marker)']],
        // A process's scratch folder and a running scan's folder are named for the process alone,
        // and hold copies named after a person's files, so each is Tabularr's whole, as the sweep of
        // the temp folder deletes it whole.
        'temp' => [
            'folders' => [
                self::SCRATCH_FOLDER_PREFIX . '({number}|{hex:12})' => 'tree',
                self::SCAN_LANES_FOLDER_PREFIX . '{number}.{hexdots}' => 'tree',
            ],
        ],
        'transcode' => ['folders' => [self::HLS_FOLDER => 'hls']],
        'hls' => ['folders' => ['{name}' => 'stream']],
        'stream' => [
            'files' => [
                'playlist.m3u8[.tmp]', '.ffmpeg_out.m3u8[.tmp]', '.served.m3u8', '.hls.(lock|canceled|alive)', self::HLS_LIMIT_FILE,
                '.segment_layout', '.restart_anchor', '.duration', '.source[_path|_stamp]', 'seg_{number}.ts[.tmp]',
            ],
        ],
        'support' => ['files' => ['support-(export|logs)_{name}.(db|log)[.gz][.{hex:8}.tmp][-(wal|shm|journal)]'], 'alone' => true],
        // A tool's folder, its staging folder, and the parts of its downloads carry its package's
        // name, so a package a later version adds is deleted too. The record keeps a folder
        // Tabularr did not install.
        'tools' => [
            'folders' => [self::TOOL_STAGING_FOLDER => 'staging', self::TOOL_DOWNLOADS_FOLDER => 'downloads', self::OCR_MODELS_FOLDER => 'models', '{word}' => 'tool'],
        ],
        'downloads' => ['files' => [self::LOCK_SUFFIX, '{word}-{hex:64}.{lowernumdots}']],
        'staging' => ['folders' => ['{word}-{any}' => 'tree']],
        'tool' => ['files' => ['{any}'], 'folders' => ['{any}' => 'tree'], 'record' => self::TOOL_RECORD_FILE],
        // The language models of Tesseract.
        'models' => ['files' => ['{word_}.traineddata']],
        'runtime' => [
            'files' => [
                // Written by the Windows service and the scripts that start the server.
                'shutdown-intent', 'refused-start', 'supervisor.lock', 'provision-preflight.(out|err)', 'port-check.{number}.out',
                // Written by an earlier version, and deleted at a start.
                'admin-port.json',
                self::ADMIN_SOCKET, self::CADDYFILE, self::POWER_INTENT, self::STOP_RECORD, self::BOOT_BANNER_PID, self::BOOT_ERROR_LOG,
                self::DATABASE_DAMAGE, self::DATABASE_EPOCH, self::DATABASE_OPENED, self::DATABASE_RECOVERY_LOCK, self::DATABASE_COMPACTION_LOCK, self::DATABASE_COMPACTION_STATE, self::IN_PLACE_EDIT_LOCK, self::DATABASE_RECOVERY_FORM,
                self::DATABASE_RECOVERY_CODE, self::DATABASE_RECOVERY_ATTEMPTS, self::DATABASE_RECOVERY_ACCOUNT, self::NEW_DATABASE_CONSENT,
                self::DIRECTORY_SIZES, self::KNOWN_BROWSER_KEY, self::LOGIN_FORM_KEY, self::API_TOKEN_FINGERPRINT_KEY, self::ADDRESS_CHECK_KEY,
                self::DOWNLOAD_TICKET_KEY, self::PRESET_SOURCE_KEY, self::PLEX_PROVIDER_KEY, self::PLEX_PROVIDER_ACTIVITY, self::PLEX_PROVIDER_HOSTS,
                self::THIS_MACHINE_NAMES, self::MIGRATE_LOG, self::MIGRATION_LOCK, self::MIGRATION_STATE, self::MIGRATION_RUNNER_STARTED,
                self::WORKER_BOOTSTRAP_LOG, self::EMBEDDED_TEXT_LOG, self::NOTIFICATION_WORKER_LOG, self::NOTIFICATIONS_LOCK,
                self::SCRIPT_TASK_PROBE_LOG, self::SCRIPT_TASK_PROBE_LOCK, self::SCRIPT_TASK_PROBE_REQUEST, self::SETUP_WEBHOOK_JOB_LOG,
                self::WAVEFORM_READ_LOG, self::SETUP_WEBHOOK_JOB_FILE, self::PROCESS_TABLE, self::TOOL_IDENTITY, self::WEB_ACTIVITY_STAMP,
                self::RUNNER_RELEASE_REQUEST, self::RUNNER_FIRST_START, self::BACKGROUND_TASK_TURNS, self::RUNNER_LAUNCH, self::RESTORE_REPORT,
                self::BACKGROUND_RESTORE_FILE, self::BACKGROUND_RESTORE_LOG, self::BACKGROUND_RESTORE_LOCK, self::BACKGROUND_RESTORE_CLAIM,
                self::MEDIA_LOCATION_MOVE, self::LIBRARY_DRAW_HOLDER, self::LIBRARY_DRAW_DROPPED, self::CHANGED_FOLDER_SCAN_LOCK, self::WEBHOOK_PORT_MOVE_LOCK, self::CLI_VIEWER_LOCK,
                self::ONLINE_PRESETS_LOCK, self::PORT_CHANGED, self::UNCONFIRMED_WEBHOOK_SAVES, self::LOOPBACK_RELAY, self::PLAIN_HTTP_VISITOR,
                self::REFUSED_HOST_NAMES, self::UNTRUSTED_PROXY, self::STARTUP_ISSUE, self::MERCURE_HISTORY, self::EARLIER_HUB_HISTORY,
                self::BACKUP_RUN_LOCK, self::RESTORE_LOCK, self::POSTER_FETCH_LOCK, self::LIBRARY_DRAW_LOCK, self::LIBRARY_EDIT_LOCK,
                self::FOLDER_COUNT_LOCK, self::TASK_DEFINITIONS_CACHE, self::DETACHED_SPAWN_SCRIPT,
                self::SPOKEN_LANGUAGE_PREFIX . '{hex:12}-{number}[-speech].wav',
            ],
            'siblings' => ['[.{name}.tmp|.{number}|' . self::SPAWN_OUTPUT_SUFFIX . ']'],
            'folders' => [
                self::BACKGROUND_LOGS_FOLDER => 'runtimelog', self::RETIRED_SCHEDULER_FOLDER => 'runtimelog', self::RETIRED_WATCHER_FOLDER => 'runtimelog',
                self::TASK_WORKER_LOGS_FOLDER => 'runtimelog', self::LIVE_LOGS_FOLDER => 'live', self::LAUNCH_LATCHES_FOLDER => 'hashes',
                self::PACING_FOLDER => 'hashes', self::SILENT_SHARES_FOLDER => 'hashes', self::REFUSED_SHARE_SCANS_FOLDER => 'hashes',
                // The bundle a Mac's server runs from, which deploy/run-app.sh builds and never changes.
                'frankenphp' => 'tree',
                self::PHP_FOLDER => 'php', self::SESSIONS_FOLDER => 'sessions', self::STARTUP_FOLDER => 'startup',
                self::RECEIVED_SUBTITLES_FOLDER => 'received', self::EMBEDDED_TEXT_FOLDER => 'texts', self::UPDATES_FOLDER => 'updates',
                self::HLS_FOLDER => 'hls', self::CADDY_FOLDER => 'caddy', self::TITLE_SORTS_FOLDER => 'sorts',
                self::SERIES_WRITERS_FOLDER => 'claims', self::MEDIA_SERVER_OWED_FOLDER => 'ledgers', self::NFO_READS_OWED_FOLDER => 'ledgers',
                self::WATCH_HISTORY_OWED_FOLDER => 'ledgers', self::POSTER_SAVES_OWED_FOLDER => 'ledgers',
                self::DOWNLOAD_TICKETS_USED_FOLDER => 'ticketmarks', self::METADATA_PROVIDER_TURNS_FOLDER => 'turns',
                self::SCAN_WALKS_FOLDER => 'scanwalks', self::SHARED_SETS_FOLDER => 'sharedsets',
                self::ADDRESS_CHECK_RECEIPTS_FOLDER => 'receipts', self::WAVEFORM_LOCKS_FOLDER => 'waveformlocks',
                self::WAVEFORM_READS_FOLDER => 'waveformreads', self::PAGE_READS_FOLDER => 'pagereads', self::HELD_CALLS_FOLDER => 'heldcalls',
                self::MKV_EDITS_FOLDER => 'mkvheaders',
            ],
        ],
        'runtimelog' => ['files' => ['(' . self::BACKGROUND_RUNNER_LOG . '|(scheduler|library-watcher|worker-{number}).log)[.{number}|' . self::SPAWN_OUTPUT_SUFFIX . ']']],
        'waveformlocks' => ['files' => ['{number}-{number}' . self::LOCK_SUFFIX]],
        'scanwalks' => ['files' => ['{number}.json']],
        'sharedsets' => ['files' => [self::FOLDER_COUNT_LOCK]],
        'waveformreads' => ['files' => [self::LOCK_SUFFIX, '{number}.json']],
        'heldcalls' => ['files' => [self::HELD_CALLS_ROOM, '{number}-{hex:12}.(part|{number}.json)']],
        'pagereads' => ['files' => ['{number}-{hex:12}.(path|lock|stop)']],
        'mkvheaders' => ['files' => ['{hex:40}.header']],
        'live' => ['files' => ['job-{number}.(log[.1]|watch|children.log|active)']],
        'hashes' => ['files' => ['{hex:40}[.(lock|json)][.{name}.tmp]']],
        'php' => ['files' => [self::PHP_INI, self::TRUSTED_ROOTS . '[.{hex:8}.tmp]']],
        'sorts' => ['files' => ['{hex:32}.(values|ended)', 'lane' . self::LOCK_SUFFIX]],
        'ledgers' => ['files' => ['{number}-{hex:16}.ledger']],
        'claims' => ['files' => ['{number}-{hex:16}.claim[' . self::LOCK_SUFFIX . ']', 'claims' . self::LOCK_SUFFIX]],
        // PHP's own session handler names these.
        'sessions' => ['files' => ['sess_{session}']],
        'ticketmarks' => ['files' => ['{number:1-12}.{hex:32}']],
        'receipts' => ['files' => ['{number:1-12}.{hex:32}']],
        'turns' => ['files' => ['{alnumdash}.turn']],
        'startup' => ['files' => ['(' . self::STARTUP_ISSUE . '|' . self::SERVED_MARK . ')[.{number}.tmp]']],
        'received' => ['folders' => ['{hex:32}' => 'receivedfiles']],
        'receivedfiles' => ['files' => ['{hex:32}.json'], 'folders' => ['.tmp' => 'uploads']],
        // An upload, under the waiting name App\Core\Files\UploadStaging gives it or the name an
        // earlier version gave it, and the empty .ignore file FileTransfer marks every folder a file
        // waits in with, which App\Core\Files\WaitingFolders names.
        'uploads' => ['files' => ['[.]upload-{hex:32}-{number}(.upload|.tabularr-part)[.complete]', '.ignore']],
        'texts' => ['files' => [self::EMBEDDED_TEXT_QUEUE_LOCK, self::EMBEDDED_TEXT_WORKER_LOCK, self::EMBEDDED_TEXT_WORKER_RESERVED], 'folders' => ['{number}-{number}-{number}' => 'text']],
        'text' => ['files' => [self::LOCK_SUFFIX, '{name}.(json|srt|ass|ssa|vtt|sup|sub|idx|txt)[.styling][.{hex}.tmp]']],
        'updates' => [
            'files' => [
                self::UPDATE_DOWNLOAD_PREFIX . '{name}(-setup.exe|.dmg)[.part]', self::UPDATE_SETUP_LOG, self::UPDATE_MAC_APP_LOG, self::UPDATE_MAC_APP_RUN,
                self::UPDATE_OUTCOME_PREFIX . '{name}.txt[.new]', self::ROOT_UPDATE_REQUEST,
            ],
            'folders' => [self::TRAY_UPDATE_FOLDER => 'tray'],
        ],
        // The request the service leaves for the tray icons, the claim of the tray that asks, and each tray's answer.
        'tray' => ['files' => [self::TRAY_UPDATE_REQUEST . '[.new]', 'claim-{hex:32}.txt', 'answer-{hex:32}-{number}-S-{numbers}.txt']],
        // The account's own folders, of which only Caddy's are Tabularr's.
        'homeconfig' => ['folders' => ['caddy' => 'caddy']],
        'homelocal' => ['folders' => ['share' => 'homeshare']],
        'homeshare' => ['folders' => ['caddy' => 'caddy']],
        // Caddy names these.
        'caddy' => ['files' => ['autosave.json', 'instance.uuid', 'last_clean.json', 'mercure.db[' . self::LOCK_SUFFIX . ']'], 'folders' => ['locks' => 'caddylocks']],
        'caddylocks' => ['files' => ['{name}' . self::LOCK_SUFFIX]],
    ];

    /** The probe a start writes in each of the app's folders, which a crash can leave, in every kind of folder. */
    public const string WRITE_PROBE = self::WRITE_PROBE_PREFIX . '{alnumdash}';

    /** What each part in braces of a pattern in {@see NAMES} matches, as a regular expression. */
    public const array PATTERN_PARTS = [
        'number' => '\d+', 'hex' => '[0-9a-f]+', 'name' => '[A-Za-z0-9._-]+', 'word' => '[a-z][a-z0-9_]*', 'word_' => '[A-Za-z0-9_]+',
        'numbers' => '[0-9-]+', 'any' => '.+', 'alnum' => '[A-Za-z0-9]+', 'alnumdash' => '[A-Za-z0-9-]+', 'alnumdots' => '[A-Za-z0-9.]+',
        'hexdots' => '[0-9a-f.]+', 'lower' => '[a-z]+', 'lowerunder' => '[a-z_]+', 'lowernum' => '[a-z0-9]+', 'lowernumdots' => '[a-z0-9.]+',
        'version' => '\d+\.\d+\.\d+[A-Za-z0-9.-]*', 'session' => '[A-Za-z0-9,-]+',
    ];

    /**
     * The entries of one kind of folder in {@see NAMES}, each one there, with an empty list, an
     * empty name, or false where the kind has none.
     *
     * @return array{files: list<string>, siblings: list<string>, folders: array<string, string>, alone: bool, needs: string, record: string, logs: bool}
     */
    public static function kind(string $kind): array
    {
        // Read by name, because the list is longer than the arrays PHPStan types entry by entry,
        // so it types each entry of the constant as any entry of any kind.
        $names = constant(self::class . '::NAMES');
        $rule = is_array($names) && is_array($names[$kind] ?? null) ? $names[$kind] : [];
        $strings = static fn(mixed $list): array => array_values(array_filter(is_array($list) ? $list : [], is_string(...)));
        $folders = [];
        foreach (is_array($rule['folders'] ?? null) ? $rule['folders'] : [] as $pattern => $folderKind) {
            if (is_string($folderKind)) {
                $folders[(string) $pattern] = $folderKind;
            }
        }

        return [
            'files' => $strings($rule['files'] ?? []),
            'siblings' => $strings($rule['siblings'] ?? []),
            'folders' => $folders,
            'alone' => ($rule['alone'] ?? false) === true,
            'needs' => is_string($rule['needs'] ?? null) ? $rule['needs'] : '',
            'record' => is_string($rule['record'] ?? null) ? $rule['record'] : '',
            'logs' => ($rule['logs'] ?? false) === true,
        ];
    }

    /** The resolved absolute root, which is null until the first resolution. */
    private static ?string $memoRoot = null;

    /** The cookie suffix, read once per process, see {@see cookieSuffix()}. */
    private static ?string $memoCookieSuffix = null;

    /** A test seam replacing the program-tree root the default is derived from. */
    private static ?string $appRootOverride = null;

    /** A test seam replacing the in-tree config.json seed probe. */
    private static ?string $seedConfigPathOverride = null;

    private function __construct() {}

    /**
     * The effective data root, always an absolute path and never empty.
     *
     * @phpstan-impure
     */
    public static function resolve(): string
    {
        if (self::$memoRoot !== null) {
            return self::$memoRoot;
        }

        $env = trim((string) getenv(self::ENV_VAR));
        if ($env !== '') {
            // The trim is for a trailing separator, and on a root-only value it takes the
            // whole string: `TABULARR_DATA_DIR=/` trims to `''`, which breaks the never-empty
            // promise directly above. Every path in the app is built by concatenating onto
            // this, so an empty root does not fail. It rebases the entire installation on
            // the drive root without a word, and `App\Tools\Provisioning` then aims a
            // recursive delete there. The value is kept as given when trimming would empty
            // it.
            $trimmed = rtrim($env, '/\\');

            return self::$memoRoot = $trimmed !== '' ? $trimmed : $env;
        }

        return self::$memoRoot = self::defaultRootFor(HostPlatform::current(), self::appRoot(), (string) getenv('HOME'));
    }

    /**
     * The root with no `TABULARR_DATA_DIR`, for a host, a program tree and a home folder.
     *
     * A Mac without a home folder in its environment falls back to the program tree, which is
     * the root every other host uses.
     */
    public static function defaultRootFor(HostPlatform $platform, string $appRoot, string $home): string
    {
        $home = rtrim(trim($home), '/');
        if ($platform === HostPlatform::MacOs && $home !== '') {
            return $home . '/' . self::MACOS_HOME_PATH;
        }

        return $appRoot . '/' . self::FOLDER_NAME;
    }

    /**
     * Eight hex digits that tell this installation's cookies from another's on the same host name.
     * A cookie is scoped by host and never by port, so two installations a browser reaches through
     * one host name share every cookie of one name, and each one's answer replaces the other's.
     *
     * The root alone does not tell them apart, because every Docker container keeps its data in
     * `/config` and every Linux package in `/var/lib/tabularr`. So the digits come from the root and
     * from the subscriber key of the live updates hub, which provisioning makes at random for each
     * installation before any server starts. The key passes through an HMAC first, so the digits say
     * nothing of it. A root whose `config.json` holds no key yet gives the digits of the root alone.
     *
     * The web server's configuration and the app both name the live updates cookie with it, so the
     * root is read with forward slashes, and in lower case where the host's names ignore case. It is
     * read once per process, because the key does not change while a server runs.
     */
    public static function cookieSuffix(): string
    {
        if (self::$memoCookieSuffix !== null) {
            return self::$memoCookieSuffix;
        }
        $root = str_replace('\\', '/', self::resolve());
        if (HostPlatform::current()->hasCaseInsensitiveNames()) {
            $root = strtolower($root);
        }
        $key = self::subscriberKey();

        return self::$memoCookieSuffix = substr(hash('xxh3', $key === '' ? $root : $root . "\0" . hash_hmac('sha256', 'cookie names', $key)), 0, 8);
    }

    /**
     * The live updates hub's subscriber key in the root's `config.json`, or '' when the file cannot
     * be read or holds none. It is read here rather than through {@see Config}, because the session
     * cookie is named before the container exists, and the Caddyfile is rendered without one.
     */
    private static function subscriberKey(): string
    {
        $text = @file_get_contents(self::configJsonPath());
        if (!is_string($text)) {
            return '';
        }
        // A file that does not decode holds no key, which the root alone then stands in for.
        $document = Json::decodeValue(str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text, $error);
        $key = is_array($document) && is_array($document['global_config'] ?? null) ? ($document['global_config']['mercure_subscriber_jwt_key'] ?? '') : '';

        return is_string($key) ? trim($key) : '';
    }

    /** The active config file, which is always inside the root. */
    public static function configJsonPath(): string
    {
        return self::resolve() . '/' . self::CONFIG_FILE;
    }

    /**
     * Where process state lives, holding the sessions, the pid markers, the detached-worker
     * logs, the HLS segments and the boot-error fallback log.
     */
    public static function runtimeDir(): string
    {
        return self::resolve() . '/' . self::RUNTIME_FOLDER;
    }

    /**
     * Where the user puts script tasks, one `.php` file each. The folder is filled by hand,
     * and the app only creates it empty, lists it and reads it. See
     * {@see \App\Core\DataFolder\HandFilledFolder}.
     */
    public static function tasksDir(): string
    {
        return self::resolve() . '/' . self::TASKS_FOLDER;
    }

    /**
     * Where the user puts the programs Script notification targets run. The folder is filled
     * by hand, and the app only creates it empty, lists it and runs a file from it. See
     * {@see \App\Core\DataFolder\HandFilledFolder}.
     */
    public static function scriptsDir(): string
    {
        return self::resolve() . '/' . self::SCRIPTS_FOLDER;
    }

    /**
     * The rendered Caddyfile, inside the data root and never inside the program directory.
     *
     * It lives beside the other per-machine generated runtime files, and Windows renders
     * its `php.ini` into `runtime/php/` for the same reason, because it is generated on this
     * machine at every start. The installer writes one, and the service re-renders it before
     * each launch so a settings change through the UI reaches the hub.
     *
     * Writing it into the program directory, at `/opt/tabularr/Caddyfile`,
     * `/app/Caddyfile` or `%ProgramFiles%\Tabularr\Caddyfile`, makes the program
     * directory a place the runtime has to be able to write. Every shape then pays for that
     * with a workaround. The .deb and the .rpm chown one file inside their otherwise
     * root-owned tree so the service account can rewrite it, and the container image chowns
     * `/app` to uid 1000. That last one is what made the container refuse to run as any
     * other user: TrueNAS's convention is uid 568, and a `user: 568:568` container died at
     * the render step before it reached anything the operator could see. With the file here
     * the program directory is read-only at runtime on every shape, and the container runs
     * as whoever owns the data. See docs/PACKAGING.md "Run the container as whoever owns the data".
     *
     * It is 0640 and owned by the service account wherever a packager sets modes, because
     * it inlines both Mercure JWT signing keys, as config.json does.
     */
    public static function caddyfilePath(): string
    {
        return self::runtimeDir() . '/' . self::CADDYFILE;
    }

    /**
     * The key of Tabularr's metadata provider for Plex, a 0600 file under the runtime folder that
     * {@see \App\Web\PlexProvider\PlexProviderKeyFile} keeps and a support export searches for.
     */
    public static function plexProviderKeyPath(): string
    {
        return self::runtimeDir() . '/' . self::PLEX_PROVIDER_KEY;
    }

    /**
     * The Mercure hub's update history, a Bolt file beside the Caddyfile that names it. It
     * lasts one server run. See {@see \App\Config\Deployment\MercureHistoryReset}.
     */
    public static function mercureHistoryPath(): string
    {
        return self::runtimeDir() . '/' . self::MERCURE_HISTORY;
    }

    /**
     * Where Caddy's admin endpoint listens, a Unix socket beside the Caddyfile. The socket
     * takes the runtime folder's access, so only the server's own account and administrators
     * can load a configuration into the server or stop it.
     */
    public static function adminSocketPath(): string
    {
        return self::runtimeDir() . '/' . self::ADMIN_SOCKET;
    }

    /**
     * Where sanitized support exports are written ({@see
     * \App\Backup\SupportExport\SupportExportService}).
     *
     * It is a directory of its own and deliberately not the backup directory, because that
     * directory means every database file in it is a restorable backup.
     * {@see \App\Backup\BackupService} adopts an unindexed file it finds there into
     * `system_backups`. A support export dropped in beside them would be offered for
     * restore, and restoring one would wipe every API key, token and login on the
     * installation. A sanitized copy is the opposite of a recovery point.
     *
     * It is not configurable, unlike `db_backup_dir`. An export is a short-lived artifact
     * the user creates, uploads and forgets, so a per-machine path for it would be a
     * setting to maintain for no benefit.
     */
    public static function supportExportDir(): string
    {
        return self::resolve() . '/' . self::SUPPORT_FOLDER;
    }

    /**
     * Where Export Table View as CSV saves its files, one per run, which the run's task monitor offers
     * for download. Like the support export it is not configurable, because a person takes
     * the file away through the browser rather than finding it on the disk.
     */
    public static function exportsDir(): string
    {
        return self::resolve() . '/' . self::EXPORTS_FOLDER;
    }

    /**
     * The one-time claim code of a fresh install, readable only by the server's account and
     * administrators. The install waits to be claimed while the file exists. See
     * {@see \App\Config\Deployment\ClaimCodeFile}.
     */
    public static function claimCodePath(): string
    {
        return self::resolve() . '/' . self::CLAIM_CODE_FILE;
    }

    /**
     * Where library lists go when `library_list_dir` is blank.
     *
     * It sits on the data disk, so a failure of that disk takes the lists with the database
     * they exist to outlive. Settings, Backups says so beside the setting.
     */
    public static function libraryListDir(): string
    {
        return self::resolve() . '/' . self::LIBRARY_LISTS_FOLDER;
    }

    /**
     * Where saved watch histories go. They say what people watched, so the folder is the app's
     * account's alone and no setting moves it to a shared one.
     */
    public static function watchHistoryDir(): string
    {
        return self::resolve() . '/' . self::WATCH_HISTORY_FOLDER;
    }

    /**
     * The file to seed the root's config.json from when it does not exist yet.
     *
     * A config.json still sitting in the program tree, which is the pre-data-root layout,
     * is used once, so an existing install carries its libraries, connections and
     * credentials into the new root on first boot with no editing. Its directory keys are
     * dropped during the copy, which {@see \App\Config\Loading\ConfigDocumentLoader} does,
     * so the seeded config points at the root rather than back at wherever the old install
     * kept things. It returns null when there is nothing to seed from, and the caller falls
     * back to the bundled template.
     */
    public static function seedTemplatePath(): ?string
    {
        $seed = self::seedConfigPath();

        return file_exists($seed) ? $seed : null;
    }

    /** Point the default's program-tree anchor at a fixture. For tests alone. */
    public static function setAppRootForTests(?string $path): void
    {
        self::$appRootOverride = $path === null ? null : rtrim($path, '/\\');
        self::$memoRoot = null;
        self::$memoCookieSuffix = null;
    }

    /** Point the in-tree config.json seed probe at a fixture. For tests alone. */
    public static function setSeedConfigPathForTests(?string $path): void
    {
        self::$seedConfigPathOverride = $path;
        self::$memoRoot = null;
        self::$memoCookieSuffix = null;
    }

    /** Drop every memoized value. For tests alone. */
    public static function resetForTests(): void
    {
        self::$appRootOverride = null;
        self::$seedConfigPathOverride = null;
        self::$memoRoot = null;
        self::$memoCookieSuffix = null;
    }

    /**
     * The name a writer gives its file from a pattern of {@see NAMES}, with each part in braces
     * replaced by the next of `$parts` in turn, as `name(FOLDER_COUNT_LOCK, 7)` gives
     * `folder-count-7.lock`. A pattern with a part that may be left out or a choice has no single
     * name, so a writer takes its name from a pattern without them.
     */
    public static function name(string $pattern, string|int ...$parts): string
    {
        $name = '';
        $from = 0;
        foreach ($parts as $part) {
            $open = strpos($pattern, '{', $from);
            $close = $open === false ? false : strpos($pattern, '}', $open);
            if ($open === false || $close === false) {
                break;
            }
            $name .= substr($pattern, $from, $open - $from) . $part;
            $from = $close + 1;
        }

        return $name . substr($pattern, $from);
    }

    /**
     * A pattern of {@see NAMES} as a regular expression that matches a whole name, without the
     * anchors and delimiters, in the syntax that PHP and .NET share.
     */
    public static function regexOf(string $pattern): string
    {
        $regex = '';
        $length = strlen($pattern);
        for ($at = 0; $at < $length; $at++) {
            $character = $pattern[$at];
            if ($character === '\\' && $at + 1 < $length) {
                $regex .= preg_quote($pattern[++$at], '~');
            } elseif ($character === '{') {
                $close = (int) strpos($pattern, '}', $at);
                $inside = explode(':', substr($pattern, $at + 1, $close - $at - 1), 2);
                $regex .= self::partRegex($inside[0], $inside[1] ?? null);
                $at = $close;
            } elseif ($character === '[') {
                $regex .= '(';
            } elseif ($character === ']') {
                $regex .= ')?';
            } elseif ($character === '(' || $character === ')' || $character === '|') {
                $regex .= $character;
            } else {
                $regex .= preg_quote($character, '~');
            }
        }

        return $regex;
    }

    /** A part in braces with a count, as `{hex:12}` or `{number:1-12}`, repeats its characters that many times. */
    private static function partRegex(string $part, ?string $count): string
    {
        $regex = self::PATTERN_PARTS[$part] ?? '';
        if ($regex === '') {
            return '';
        }
        if ($count === null) {
            return $regex;
        }

        return substr($regex, 0, -1) . '{' . str_replace('-', ',', $count) . '}';
    }

    /**
     * The deployed checkout's own directory, the one holding `web/`, `bin/` and `vendor/`.
     * It is distinct from the data root above: this is program and that is state.
     *
     * It is public because the Caddyfile renderer serves this folder and watches it in worker
     * mode. No setting names another one.
     */
    public static function programRoot(): string
    {
        return self::appRoot();
    }

    private static function appRoot(): string
    {
        return self::$appRootOverride ?? dirname(__DIR__, 2);
    }

    private static function seedConfigPath(): string
    {
        return self::$seedConfigPathOverride ?? __DIR__ . '/config.json';
    }
}
