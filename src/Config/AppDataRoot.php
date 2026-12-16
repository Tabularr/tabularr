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
        return self::resolve() . '/config.json';
    }

    /**
     * Where process state lives, holding the sessions, the pid markers, the detached-worker
     * logs, the HLS segments and the boot-error fallback log.
     */
    public static function runtimeDir(): string
    {
        return self::resolve() . '/runtime';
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
        return self::runtimeDir() . '/Caddyfile';
    }

    /**
     * The key of Tabularr's metadata provider for Plex, a 0600 file under the runtime folder that
     * {@see \App\Web\PlexProvider\PlexProviderKeyFile} keeps and a support export searches for.
     */
    public static function plexProviderKeyPath(): string
    {
        return self::runtimeDir() . '/plex-provider.json';
    }

    /**
     * The Mercure hub's update history, a Bolt file beside the Caddyfile that names it. It
     * lasts one server run. See {@see \App\Config\Deployment\MercureHistoryReset}.
     */
    public static function mercureHistoryPath(): string
    {
        return self::runtimeDir() . '/mercure-history.db';
    }

    /**
     * Where Caddy's admin endpoint listens, a Unix socket beside the Caddyfile. The socket
     * takes the runtime folder's access, so only the server's own account and administrators
     * can load a configuration into the server or stop it.
     */
    public static function adminSocketPath(): string
    {
        return self::runtimeDir() . '/admin.sock';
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
        return self::resolve() . '/support';
    }

    /**
     * Where Export Table View as CSV saves its files, one per run, which the run's task monitor offers
     * for download. Like the support export it is not configurable, because a person takes
     * the file away through the browser rather than finding it on the disk.
     */
    public static function exportsDir(): string
    {
        return self::resolve() . '/exports';
    }

    /**
     * The one-time claim code of a fresh install, readable only by the server's account and
     * administrators. The install waits to be claimed while the file exists. See
     * {@see \App\Config\Deployment\ClaimCodeFile}.
     */
    public static function claimCodePath(): string
    {
        return self::resolve() . '/claim-code.txt';
    }

    /**
     * Where library lists go when `library_list_dir` is blank.
     *
     * It sits on the data disk, so a failure of that disk takes the lists with the database
     * they exist to outlive. Settings, Backups says so beside the setting.
     */
    public static function libraryListDir(): string
    {
        return self::resolve() . '/library-lists';
    }

    /**
     * Where saved watch histories go. They say what people watched, so the folder is the app's
     * account's alone and no setting moves it to a shared one.
     */
    public static function watchHistoryDir(): string
    {
        return self::resolve() . '/watch-history';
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
