<?php

declare(strict_types=1);

namespace App\Config;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Cli\RunEnvironment;
use App\Config\Cli\RunOptions;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\MercureConfigDefaults;
use App\Config\Model\MountMap;
use App\Core\Logging\LogPaths;
use App\Core\ScriptTaskApi;
use App\Core\Utils\Cast;

/**
 * The application's core configuration: global paths/directories, log level, and the
 * database-backed settings overlay hydrated at runtime.
 *
 * It is installation-scoped rather than run-scoped. Everything belonging to one run, which
 * is the master options and their precedence chain, lives on {@see RunOptions}, because a
 * container singleton that also carried per-job flags is the shape that leaks one job's
 * `dry_run` into the next. Inject {@see RunOptions} for those. Two options resolve across
 * both stores and say so: {@see RunOptions::isSkipHidden()} lives there and
 * {@see getMediaInfoWorkers()} here.
 *
 * It is deliberately narrow, and each neighboring concern has its own owner.
 * {@see RunOptions} owns the per-run master options.
 * {@see \App\Config\Cli\CliArgsParser} and {@see \App\Config\Cli\OptionSpecRegistry} own
 * CLI parsing. {@see \App\Config\Loading\ConfigDocumentLoader} and
 * {@see \App\Config\Loading\ConfigNormalizer} own loading and normalizing config.json.
 * {@see \App\Config\Loading\DirectoryValidator} owns boot-time directory and path
 * validation. {@see \App\Connections\Registry\ConnectionRegistry} and
 * {@see \App\Config\Registry\LibraryRegistry} own connection and library reads.
 * {@see \App\Config\Writing\ConfigJsonStore} owns config.json writes.
 * {@see \App\Realtime\Mercure\MercureSettingsFactory} owns Mercure resolution, and this
 * class only exposes the raw defaults through {@see getMercureConfigDefaults()}.
 */
#[ScriptTaskApi('The base constructor takes it, and a script passes it on and reads nothing from it.')]
class Config
{
    /** The folder of the app's own in a Transcode Directory a person chose. */
    public const string HLS_IN_CHOSEN_FOLDER = 'transcode/hls';

    // from json config
    private readonly string $appDir;
    private readonly string $dataDir;
    private readonly string $logDir;
    private readonly string $dbDir;
    private string $dbBackupDir;
    private string $trashDir;
    private string $tempDir;
    private string $transcodeDir;
    private string $minimumLogLevel;
    private string $taskLogLevel;
    private string $securityAuthenticationMethod;
    private string $securityAuthenticationRequired;
    private string $securityTrustedProxies;
    private string $securityNetworkAccess;
    private string $securityAllowedNetworks;
    private string $securityApiAllowedOrigins;
    private string $securityCertificateValidation;
    /** Resolved by LogPaths::mainLogFilename(), and global_config.main_log_filename overrides it. */
    private readonly string $mainLogFilename;

    private int $tdarrCacheTtl;

    private string $mercureSubscribeUrl;
    private string $mercurePublisherJwtKey;
    private string $mercureSubscriberJwtKey;
    private string $mercureJwt;

    private int $mediainfoWorkersFromConfig;

    /** True when `mediainfo_workers` is the {@see SettingsRegistry::AUTO} sentinel. */
    private bool $mediainfoWorkersAuto = false;

    /** `library_cache_size_mb` from global_config, or 0 when it is absent. */
    private int $libraryCacheSizeMbFromConfig = 0;

    /** True when `library_cache_size_mb` is the {@see SettingsRegistry::AUTO} sentinel. */
    private bool $libraryCacheSizeMbAuto = false;

    /**
     * Resolver for the machine-derived settings. It is built here rather than injected,
     * because the composition root constructs this object before the container exists, and
     * {@see \App\Config\Automatic\AutomaticSettings} takes no required dependencies for
     * that reason. It is created lazily, so a Config that never reads an automatic setting
     * never probes the host.
     */
    private ?AutomaticSettings $automaticSettings = null;

    /** The client-prefix to server-path topology from config.json's `path_mappings`. */
    private MountMap $mountMap;

    private readonly string $configJsonPath;

    // dynamically generated
    private readonly string $logFile;
    private readonly string $scriptName;
    private readonly bool $logsToTaskLog;

    /**
     * The per-run master options. They are created here rather than injected, because the
     * composition root builds this object before the container exists. The container then
     * resolves {@see RunOptions} to this instance, so the whole process shares one.
     *
     * The object is never replaced after construction, because
     * {@see RunOptions::beginRun()} rebuilds the state inside it, so holding the reference
     * is safe.
     */
    private readonly RunOptions $runOptions;

    /** @var array<string, mixed> */
    private array $jsonConfig;

    // The database-backed settings overlay, loaded at runtime by the web bootstrap.
    /** @var array<string, mixed> */
    private array $databaseSettings = [];

    /** True once {@see setDatabaseSettings()} has run in this process. */
    private bool $databaseSettingsLoaded = false;

    /**
     * Initialize the config from the JSON defaults and the CLI arguments.
     *
     * @param array<string, mixed> $cliArguments the configuration array, usually from the
     *                                     CLI arguments
     * @param string|null $configJsonPath the path to the JSON config file. Null means the
     *                                     active config.json, either the legacy in-tree one
     *                                     or {data-root}/config.json, resolved by
     *                                     {@see AppDataRoot}. A test passes an explicit
     *                                     fixture.
     * @param bool $readsNewerSchema  Whether a document a newer version wrote is read rather than
     *                                     refused. Only the restore offer passes it, to find the
     *                                     database and the backup folders that document names,
     *                                     and nothing it builds writes the document.
     * @param array<string, mixed> $programArguments the options a program in bin/ gives its own
     *                                     start, see {@see RunOptions::__construct()}
     */
    public function __construct(
        array   $cliArguments = [],
        ?string $configJsonPath = null,
        bool    $readsNewerSchema = false,
        array   $programArguments = [],
    ) {
        $configJsonPath ??= AppDataRoot::configJsonPath();

        // In data-root mode a missing config.json is seeded from the legacy in-tree file
        // when one exists, so a TABULARR_DATA_DIR migration carries the install's config over, and
        // otherwise from the bundled template.
        $documentResult = (new ConfigDocumentLoader())->load(
            $configJsonPath,
            AppDataRoot::seedTemplatePath() ?? __DIR__ . '/.config.json.template',
        );
        if ($documentResult->isFailure()) {
            // An unreadable or invalid config.json is a fatal bootstrap failure. This is
            // the one sanctioned place to throw rather than return a Result.
            throw new \RuntimeException($documentResult->getMessage());
        }
        $this->jsonConfig = $documentResult->getValue();
        $schemaRefusal = ConfigSchemaGate::refusalForDocument($this->jsonConfig);
        if ($schemaRefusal !== null && !$readsNewerSchema) {
            throw new \RuntimeException($schemaRefusal);
        }
        $this->configJsonPath = $configJsonPath;

        /** @var array<string, mixed> $globalConfig */
        $globalConfig = $this->jsonConfig['global_config'] ?? [];
        if (!is_array($globalConfig)) {
            $globalConfig = [];
        }

        // These values are boot-only. Log sinks and database handles are opened against
        // them, so changing one requires a restart by design, and they are deliberately not
        // part of applyGlobalRuntimeSettings() or refreshFromDocument().
        $this->appDir = (string) realpath(dirname(__DIR__, 2));
        $this->dataDir = $this->resolveDataDir();
        // LogPaths narrows the two log keys rather than Cast, because BootError reads the
        // same two out of the same document before this class exists. One narrowing for
        // both readers is the only way they cannot name different files.
        $this->logDir = LogPaths::configuredValue($globalConfig['log_dir'] ?? '');
        $this->dbDir = Cast::toString($globalConfig['db_dir'] ?? '');
        $this->mainLogFilename = LogPaths::mainLogFilename($globalConfig['main_log_filename'] ?? '');

        // This runs before applyGlobalRuntimeSettings(), which pushes `skip_hidden` into
        // it. Tier 1 of the precedence chain is RunOptions' own baseline. A document's
        // retired `defaults` section is ignored.
        $this->runOptions = new RunOptions(
            $cliArguments,
            $programArguments,
            startedByRunWithoutLogFile: getenv(RunEnvironment::WRITES_LOG_FILE) === '0',
        );

        $this->applyGlobalRuntimeSettings($globalConfig);
        $this->applyMountMap($this->jsonConfig);

        global $argv;
        if (PHP_SAPI === 'cli' && strlen((string) $argv[0]) < 1) {
            throw new \RuntimeException('Failed to get script name.');
        }

        // A process running one task, such as a scan's lane child, inherits TASK_HANDLE and
        // logs to `<handle>.log`. The CLI runner and the worker set it once they resolve
        // the task, and point their own log there for the run.
        $taskScriptName = $this->sanitizeScriptName((string) getenv('TASK_HANDLE'));

        $this->logsToTaskLog = $taskScriptName !== '';
        if ($taskScriptName !== '') {
            $scriptName = $taskScriptName;
        } else {
            $overrideName = trim((string) getenv('TASK_SCRIPT_NAME'));
            if ($overrideName !== '') {
                $scriptName = $overrideName;
            } else {
                $scriptSource = PHP_SAPI === 'cli'
                    ? Cast::toString($argv[0])
                    : Cast::toString($_SERVER['SCRIPT_NAME'] ?? 'web/index.php');
                $scriptName = basename($scriptSource, '.php');
            }
        }

        if ($scriptName === '') {
            $scriptName = PHP_SAPI === 'cli' ? 'script' : 'web';
        }
        $this->scriptName = $scriptName;

        $this->logFile = LogPaths::processLogFile($this->getLogDir(), $this->scriptName);

    }

    /**
     * (Re)assign every `global_config` value that is safe to refresh at runtime.
     *
     * It is split out of the constructor so {@see refreshFromDocument()} can re-apply the
     * same values to a long-lived FrankenPHP worker's Config after a config.json write,
     * without a restart. The boot-only values are deliberately excluded, covering data_dir,
     * log_dir, db_dir, main_log_filename, appDir, logFile and scriptName, because the log
     * sinks and database handles are already open against them.
     *
     * @param array<string, mixed> $globalConfig the document's `global_config` section
     */
    private function applyGlobalRuntimeSettings(array $globalConfig): void
    {
        $this->dbBackupDir = Cast::toString($globalConfig['db_backup_dir'] ?? '');
        $this->trashDir = Cast::toString($globalConfig['trash_dir'] ?? '');
        $this->tempDir = Cast::toString($globalConfig['temp_dir'] ?? '');
        $this->transcodeDir = Cast::toString($globalConfig['transcode_dir'] ?? '');
        $this->minimumLogLevel = strtolower(trim(Cast::toString($globalConfig['minimum_log_level'] ?? SettingsRegistry::defaultFor('minimum_log_level'))));
        $this->taskLogLevel = strtolower(trim(Cast::toString($globalConfig['task_log_level'] ?? SettingsRegistry::defaultFor('task_log_level'))));

        // The security policy. It is re-applied here rather than in the constructor alone,
        // so a save on Settings, Security reaches every FrankenPHP worker on its next request
        // with no restart. A hand-edit of config.json moves no cache version, so a worker reads
        // it after a restart or the app's next config write. The defaults
        // come from SettingsRegistry so this reader cannot drift from the catalog. The
        // credential itself is not config, it is a row in `users`.
        $this->securityAuthenticationMethod = strtolower(trim(Cast::toString(
            $globalConfig['security_authentication_method'] ?? SettingsRegistry::defaultFor('security_authentication_method'),
        )));
        $this->securityAuthenticationRequired = strtolower(trim(Cast::toString(
            $globalConfig['security_authentication_required'] ?? SettingsRegistry::defaultFor('security_authentication_required'),
        )));
        $this->securityTrustedProxies = trim(Cast::toString(
            $globalConfig['security_trusted_proxies'] ?? SettingsRegistry::defaultFor('security_trusted_proxies'),
        ));
        $this->securityNetworkAccess = strtolower(trim(Cast::toString(
            $globalConfig['security_network_access'] ?? SettingsRegistry::defaultFor('security_network_access'),
        )));
        $this->securityAllowedNetworks = trim(Cast::toString(
            $globalConfig['security_allowed_networks'] ?? SettingsRegistry::defaultFor('security_allowed_networks'),
        ));
        $this->securityApiAllowedOrigins = trim(Cast::toString(
            $globalConfig['security_api_allowed_origins'] ?? SettingsRegistry::defaultFor('security_api_allowed_origins'),
        ));
        $this->securityCertificateValidation = strtolower(trim(Cast::toString(
            $globalConfig['security_certificate_validation'] ?? SettingsRegistry::defaultFor('security_certificate_validation'),
        )));

        $this->tdarrCacheTtl = Cast::toInt($globalConfig['tdarr_cache_ttl'] ?? SettingsRegistry::defaultInt('tdarr_cache_ttl'));

        $this->mercureSubscribeUrl = trim(Cast::toString($globalConfig['mercure_subscribe_url'] ?? ''));
        // The retired `mercure_publisher_key` and `mercure_subscriber_key` pair is not read
        // here and must not be re-added as a fallback. Their value moved into the jwt keys,
        // and {@see \App\Config\Migration\MercureLegacyKeyMigration} deleted the keys
        // themselves from the document.
        $this->mercurePublisherJwtKey = trim(Cast::toString($globalConfig['mercure_publisher_jwt_key'] ?? ''));
        $this->mercureSubscriberJwtKey = trim(Cast::toString($globalConfig['mercure_subscriber_jwt_key'] ?? ''));
        $this->mercureJwt = trim(Cast::toString($globalConfig['mercure_jwt'] ?? ''));

        // global_config may override the baseline value for mediainfo_workers.
        //
        // The sentinel is checked before the int cast and must stay that way.
        // Cast::toInt('auto') is 0, which is indistinguishable from absent here and would
        // fall through to the CLI baseline rather than sizing for the machine. An absent
        // key resolves to the registry default, which for this key is the sentinel, so a
        // config.json written before Automatic existed picks it up on upgrade rather than
        // keeping a fixed 4 nobody chose. Defaulting to '' here would make never
        // configured mean something the registry does not say, which is the drift the
        // registry exists to prevent.
        $this->mediainfoWorkersAuto = SettingsRegistry::isAutoValue(
            'mediainfo_workers',
            Cast::toString($globalConfig['mediainfo_workers'] ?? SettingsRegistry::defaultFor('mediainfo_workers')),
        );
        $this->mediainfoWorkersFromConfig = (!$this->mediainfoWorkersAuto && isset($globalConfig['mediainfo_workers']))
            ? max(1, Cast::toInt($globalConfig['mediainfo_workers']))
            : 0; // 0 = not set in global_config; fall through to the run tier

        // The same shape as mediainfo_workers, but a bool, and it belongs to the run rather
        // than to the installation, so it is pushed to its owner rather than resolved here.
        // Null means absent from global_config, which is not the same as false:
        // {@see RunOptions::isSkipHidden()} then falls through to the engine baseline. It is
        // pushed from here rather than read there, so a config.json write reaches a
        // long-lived worker through the same refreshFromDocument() path as every other
        // value.
        $this->runOptions->applyConfigDocumentValues(
            isset($globalConfig['skip_hidden']) ? Cast::toBool($globalConfig['skip_hidden']) : null,
        );

        // The library page-cache size. It lives in config.json alone and is read here
        // rather than through settingInt(), because MainDatabase applies it while
        // opening the library database, which is strictly before app_settings can be
        // hydrated from that database. A database-backed key would resolve to its default
        // on every boot and say nothing. It uses the same sentinel-before-cast ordering,
        // and the same rule that absent means the registry default, as mediainfo_workers
        // above.
        $this->libraryCacheSizeMbAuto = SettingsRegistry::isAutoValue(
            'library_cache_size_mb',
            Cast::toString($globalConfig['library_cache_size_mb'] ?? SettingsRegistry::defaultFor('library_cache_size_mb')),
        );
        $this->libraryCacheSizeMbFromConfig = (!$this->libraryCacheSizeMbAuto && isset($globalConfig['library_cache_size_mb']))
            ? max(0, Cast::toInt($globalConfig['library_cache_size_mb']))
            : 0; // 0 = absent; getLibraryCacheSizeMb() sizes it automatically.
    }

    /**
     * Normalize the client-mount topology from a decoded config.json document. An absent
     * value gives the built-in z: and x: default, so an existing config.json behaves
     * identically.
     *
     * @param array<string, mixed> $document the full decoded config.json document
     */
    private function applyMountMap(array $document): void
    {
        $pathMappings = $document['path_mappings'] ?? null;
        $clientMounts = is_array($pathMappings) ? ($pathMappings['client_mounts'] ?? null) : null;
        $clientFilesystem = is_array($pathMappings) ? ($pathMappings['client_filesystem'] ?? null) : null;
        $this->mountMap = ConfigNormalizer::normalizeMountMap($clientMounts, $clientFilesystem);
    }

    /**
     * Re-apply the runtime-refreshable global_config values from a freshly loaded
     * config.json document.
     *
     * {@see \App\Config\Loading\ConfigSettingsHydrator} calls it per request, so a
     * config.json edit propagates to a long-lived worker. The boot-only values are
     * deliberately not refreshed, covering data_dir, log_dir, db_dir and
     * main_log_filename, because they require a restart.
     *
     * @param array<string, mixed> $document the full decoded config.json document
     */
    public function refreshFromDocument(array $document): void
    {
        $this->jsonConfig = $document;

        /** @var array<string, mixed> $globalConfig */
        $globalConfig = $document['global_config'] ?? [];
        if (!is_array($globalConfig)) {
            $globalConfig = [];
        }

        $this->applyGlobalRuntimeSettings($globalConfig);
        $this->applyMountMap($document);
    }

    /**
     * The effective mediainfo worker count, and the one method every consumer reads.
     *
     * It is one of the two options that resolve across both stores, which is why it stays
     * on Config rather than moving to {@see RunOptions} with the rest of the master
     * options. The run tiers live there, and `global_config.mediainfo_workers` and the
     * Automatic resolver live here. {@see RunOptions::getMediaInfoWorkers()} returns the
     * run tier alone and says so.
     *
     * The precedence runs from an explicit CLI flag, then this run's own option, then
     * Automatic, then `global_config.mediainfo_workers`, then the engine baseline.
     * config.json is the only stored owner, and there is deliberately no `app_settings`
     * overlay.
     *
     * Automatic sits where the config.json value it replaces sat, above the engine
     * baseline and below everything more specific. An explicit `--workers` flag wins, and
     * so does a per-run value from {@see RunOptions::setScriptDefaults()}, which is the
     * path a webhook's or a batch context's per-job option rides through. Both are somebody
     * stating a number for this particular run, which is a more specific instruction than a
     * standing preference to let the app decide.
     */
    public function getMediaInfoWorkers(): int
    {
        if ($this->runOptions->hasCliOverride('mediainfo_workers')) {
            return $this->runOptions->getMediaInfoWorkers();
        }
        if ($this->mediainfoWorkersAuto && !$this->runOptions->hasScriptDefault('mediainfo_workers')) {
            return $this->automaticSettings()->mediaInfoWorkers()->asInt();
        }
        // The global_config value overrides the engine baseline.
        if ($this->mediainfoWorkersFromConfig > 0) {
            return $this->mediainfoWorkersFromConfig;
        }
        return $this->runOptions->getMediaInfoWorkers();
    }

    /**
     * Whether the number {@see getMediaInfoWorkers()} gives is Automatic's, which is then the
     * most reads at once a run may use while it measures how many read fastest, rather than a
     * number somebody set, which a run uses as it is. It is the same precedence, so a run
     * option or a command line flag that names a number is a number set by hand.
     */
    public function mediaInfoWorkersAreAutomatic(): bool
    {
        return $this->mediainfoWorkersAuto
            && !$this->runOptions->hasCliOverride('mediainfo_workers')
            && !$this->runOptions->hasScriptDefault('mediainfo_workers');
    }

    /**
     * The per-run master options for this process.
     *
     * It exists so the container can bind {@see RunOptions} to the same instance this
     * object created. See {@see \App\Kernel\Definitions\CoreDefinitions}. Everything else
     * injects {@see RunOptions} directly. Reaching for it through Config is sanctioned in
     * four places, each of which already holds a Config and needs that object's instance.
     *
     * {@see \App\Kernel\Definitions\CoreDefinitions} is the binding itself.
     *
     * {@see \App\MediaProcessing\Pipeline\Processors\ProvidesCommonServices::initCommonServices()} is handed a
     * Config by its user's constructor and latches the run options off it, so a trait user
     * gets both without a second constructor argument.
     *
     * {@see \App\Config\Loading\ConfigSettingsHydrator::hydrate()} hydrates the Config it was
     * given and pushes tier 2, the `tasks.default_*` keys, into that same object's run
     * options in the same pass.
     *
     * {@see \App\Core\Database\MainDatabase} reads the database file name define from it.
     * About 60 tests construct that class with a Config alone, and an optional
     * {@see RunOptions} parameter would need a container binding that, once missed, drops
     * the define without an error.
     *
     * A new call site is none of these, and injects {@see RunOptions}.
     */
    public function runOptions(): RunOptions
    {
        return $this->runOptions;
    }

    /**
     * The machine-derived resolver, created on first use.
     *
     * {@see \App\Config\Automatic\AutomaticSettings} declares no required constructor
     * parameters so that this is legitimate here. See its constructor docblock.
     */
    public function automaticSettings(): AutomaticSettings
    {
        return $this->automaticSettings ??= new AutomaticSettings();
    }

    /**
     * How many scan enrichment lanes run at once, with the reason for the number.
     *
     * Automatic reads the memory available at the moment of the call, so a scan asks when
     * its lanes start rather than when this object loaded. A number set by hand is held to
     * the registry's bounds, as a hand edit of config.json can write anything.
     *
     * @param int $providerLanes How many metadata provider lanes start beside the counted ones,
     *     which Automatic plans memory for before it counts the others.
     * @param int $scanFiles How many files the scan walked, which the memory Automatic keeps
     *     for the scanning process grows with, or 0 when that is not known.
     * @return array{int, string} The count and one sentence saying where it came from.
     */
    public function scanLanesAtOnce(int $providerLanes = 0, int $scanFiles = 0): array
    {
        $key = 'scan.parallel_enrichment_processes';
        $stored = $this->fileSettingString($key);
        if (SettingsRegistry::isAutoValue($key, $stored)) {
            $resolved = $this->automaticSettings()->scanLanes($providerLanes, $scanFiles);

            return [$resolved->asInt(), 'Automatic: ' . $resolved->derivation];
        }

        $bounds = SettingsRegistry::intBounds($key);
        $count = max($bounds['min'] ?? 1, min($bounds['max'] ?? PHP_INT_MAX, Cast::toInt($stored)));

        return [$count, 'set on the Scanning settings page'];
    }

    /**
     * How many tasks may run at once across every task type, `tasks.max_parallel_workers`.
     *
     * Automatic resolves through {@see AutomaticSettings::taskWorkers()} on every call, as
     * the queue asks each time it drains. A number set by hand is held to the registry's
     * bounds, as a hand edit of config.json can write anything.
     */
    public function maxParallelTasks(): int
    {
        $key = 'tasks.max_parallel_workers';
        $stored = $this->fileSettingString($key);
        if (SettingsRegistry::isAutoValue($key, $stored)) {
            return $this->automaticSettings()->taskWorkers()->asInt();
        }

        $bounds = SettingsRegistry::intBounds($key);

        return max($bounds['min'] ?? 1, min($bounds['max'] ?? PHP_INT_MAX, Cast::toInt($stored)));
    }

    public function getAppDir(): string
    {
        return $this->appDir;
    }

    public function getDataDir(): string
    {
        return $this->dataDir;
    }

    public function getLogDir(): string
    {
        return $this->logDir !== '' ? $this->logDir : $this->resolveDataSubDir('logs');
    }

    public function getDbDir(): string
    {
        return $this->dbDir !== '' ? $this->dbDir : $this->resolveDataSubDir('databases');
    }

    /**
     * The directory database backups are written to. An explicit value wins, then the
     * {data_dir}/backups fallback, then the empty string, at which point BackupService
     * falls back to <approot>/archive/backups.
     */
    public function getDbBackupDir(): string
    {
        return $this->dbBackupDir !== '' ? $this->dbBackupDir : $this->resolveDataSubDir('backups');
    }

    /**
     * The configured trash directory, or '' when each library keeps its own `.trash`.
     *
     * There is deliberately no {data_dir}/trash fallback. Trash must live on the media
     * filesystem so a trash move stays a same-device rename, and a data-root default would
     * turn every delete into a full cross-device copy without saying so.
     * {@see \App\Library\Cleanup\TrashLocations} is the only reader that decides
     * anything from it.
     */
    public function getTrashDir(): string
    {
        return $this->trashDir;
    }

    /**
     * The app's own scratch root, holding mediainfo and ffprobe list files, command
     * wrappers and a sidecar staged for a tool to consume.
     *
     * A processor's output does not go here. `temp_placement` decides that and
     * {@see \App\Core\Files\OutputTempPathProvider} resolves it, and a media output under
     * the default placement never comes near this directory. The distinction matters
     * because one directory serving both concerns loses the concern that had to be on the
     * media's filesystem.
     *
     * A configured `temp_dir` still moves the scratch, because someone who pointed it at a
     * scratch volume meant that for everything the app writes there.
     */
    public function getTempDir(): string
    {
        return $this->tempDir !== '' ? $this->tempDir : $this->resolveDataSubDir('temp');
    }

    public function getTranscodeDir(): string
    {
        return $this->transcodeDir !== '' ? $this->transcodeDir : $this->resolveDataSubDir('transcode');
    }

    /**
     * Returns the root HLS transcode directory where ffmpeg writes segment files.
     *
     * A configured `transcode_dir` belongs to the user and may be a scratch volume they
     * also use for other things, so the app keeps its work under a `transcode/` subfolder
     * of it, at `{transcode_dir}/transcode/hls`.
     *
     * The default is the data root's own `transcode/` directory, which the app already owns
     * outright. Nesting a second `transcode/` inside it buys nothing and reads as a
     * mistake, as `data/transcode/transcode/hls`, so the default lands straight at
     * `{data_dir}/transcode/hls`.
     */
    public function getTranscodeHlsDir(): string
    {
        $td = $this->getTranscodeDir();
        if ($td === '') {
            return '';
        }
        if ($this->transcodeDir === '') {
            return $td . DIRECTORY_SEPARATOR . 'hls';
        }
        return $td . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::HLS_IN_CHOSEN_FOLDER);
    }

    public function getLogFile(): string
    {
        return $this->logFile;
    }

    /**
     * The path to the shared application log, which aggregates the Info and above output
     * from every script in one place, covering the web tier, the task worker and the
     * individual tasks. The per-script logs are unchanged, and this is a secondary fan-out
     * target.
     */
    public function getMainLogFile(): string
    {
        return LogPaths::mainLogFile($this->getLogDir(), $this->mainLogFilename);
    }

    public function getScriptName(): string
    {
        return $this->scriptName;
    }

    /** True when this process's own log is a task's log, named by `TASK_HANDLE` at boot. */
    public function logsToTaskLog(): bool
    {
        return $this->logsToTaskLog;
    }

    public function getMinimumLogLevel(): string
    {
        return $this->minimumLogLevel;
    }

    /**
     * `library_cache_size_mb` is the library connection's `PRAGMA cache_size` ceiling.
     *
     * A ceiling, not an allocation. SQLite fills the page cache lazily, so a process holds
     * its working set and no more, and this is what bounds that working set.
     *
     * Measured on a copy of a large production library. The folder group-count reads
     * one index whose working set is 55.8 MB, and every ceiling from 16 MB to 400 MB
     * answers it in 81 to 86 ms warm. With the OS page cache dropped first, `read_bytes` is
     * the same at every ceiling, so a larger one saves no disk read. Resident memory does
     * follow the ceiling: 138.8 MB of anonymous memory at 64 MB against 594.7 MB at 256 MB,
     * over the same workload.
     *
     * The one case the sweep does not cover is a database that does not fit in the OS page
     * cache, where a miss is a real disk read. That install pins this setting.
     *
     * It lives in config.json alone. See the note in {@see applyGlobalRuntimeSettings()} for why it
     * cannot be an app_settings key.
     */
    public function getLibraryCacheSizeMb(): int
    {
        if ($this->libraryCacheSizeMbAuto) {
            return $this->automaticSettings()->libraryCacheSizeMb()->asInt();
        }

        if ($this->libraryCacheSizeMbFromConfig > 0) {
            return $this->libraryCacheSizeMbFromConfig;
        }

        // This is unreachable while the registry default is the sentinel, because the
        // branch above owns that, and it stays correct for a config.json that pins the key
        // to a non-numeric value that is not the sentinel either.
        return SettingsRegistry::LIBRARY_CACHE_AUTO_MB;
    }

    /**
     * Whether `library_cache_size_mb` is Automatic, so the size is Tabularr's to choose rather
     * than a value a person set. A task worker holds the library's page cache lower while it is,
     * and follows a value a person set as it is.
     */
    public function libraryCacheSizeIsAutomatic(): bool
    {
        return $this->libraryCacheSizeMbAuto;
    }

    /** `task_log_level`, the task-history capture threshold, owned by config.json as minimum_log_level is. */
    public function getTaskLogLevel(): string
    {
        return $this->taskLogLevel;
    }

    /**
     * `security_authentication_method`, which is `forms`, `basic` or `none`.
     *
     * It is a raw string. {@see \App\Web\Security\AuthMethod::fromSetting()} turns it into
     * a checked value, so an unrecognized hand-edit degrades to the registry default rather
     * than to whichever branch happens to fall through.
     */
    public function getSecurityAuthenticationMethod(): string
    {
        return $this->securityAuthenticationMethod;
    }

    /** `security_authentication_required`, which is `enabled` or `disabled_for_local_addresses`. */
    public function getSecurityAuthenticationRequired(): string
    {
        return $this->securityAuthenticationRequired;
    }

    /**
     * `security_trusted_proxies`, the comma-separated CIDRs whose `X-Forwarded-For` is
     * believed. Empty, which is the default, means the client IP is `REMOTE_ADDR` and
     * nothing else. See {@see \App\Web\Security\ClientAddress}.
     */
    public function getSecurityTrustedProxies(): string
    {
        return $this->securityTrustedProxies;
    }

    /**
     * `security_network_access`, which is `local_only` or `anywhere`.
     *
     * It is a raw string. {@see \App\Web\Security\NetworkAccess::fromSetting()} turns it into
     * the policy, and reads an unknown value as the default.
     */
    public function getSecurityNetworkAccess(): string
    {
        return $this->securityNetworkAccess;
    }

    /**
     * `security_allowed_networks`, the comma-separated CIDRs that count as local for Network
     * access alone. See {@see \App\Web\Security\NetworkAccessGuard}.
     */
    public function getSecurityAllowedNetworks(): string
    {
        return $this->securityAllowedNetworks;
    }

    /**
     * `security_api_allowed_origins`, the comma-separated web origins whose pages may call the
     * public API from a browser. See {@see \App\Web\Security\ApiCors}.
     */
    public function getSecurityApiAllowedOrigins(): string
    {
        return $this->securityApiAllowedOrigins;
    }

    /** `security_certificate_validation`: `enabled`, `disabled_for_local_addresses` or `disabled`. */
    public function getSecurityCertificateValidation(): string
    {
        return $this->securityCertificateValidation;
    }

    public function getTdarrCacheTtl(): int
    {
        return $this->tdarrCacheTtl;
    }

    /**
     * The raw config.json `global_config.mercure_*` values, with no environment or database
     * overlay. {@see \App\Realtime\Mercure\MercureSettingsFactory} is the single place that
     * resolves these into the effective connection settings.
     */
    public function getMercureConfigDefaults(): MercureConfigDefaults
    {
        return new MercureConfigDefaults(
            $this->mercureSubscribeUrl,
            $this->mercurePublisherJwtKey,
            $this->mercureSubscriberJwtKey,
            $this->mercureJwt,
        );
    }

    public function getConfigJsonPath(): string
    {
        return $this->configJsonPath;
    }

    /**
     * The resolved client-prefix to server-path topology, from config.json's
     * `path_mappings`. {@see \App\Core\Utils\MountMapResolver} consumes it for path
     * matching and conversion.
     */
    public function getMountMap(): MountMap
    {
        return $this->mountMap;
    }

    /**
     * Resolve the effective data_dir: always the data root ({@see AppDataRoot}).
     *
     * config.json cannot override it, because the file lives inside the root and honoring a
     * `data_dir` key there would be circular. The key is accepted and ignored so an older
     * config seeded into a root does not fail to load. The per-directory keys, such as
     * `log_dir` and `db_dir`, remain the supported way to put an individual directory
     * somewhere else.
     */
    private function resolveDataDir(): string
    {
        return AppDataRoot::resolve();
    }

    /**
     * Return {data_dir}/{subDir} when data_dir is set, empty string otherwise.
     */
    private function resolveDataSubDir(string $subDir): string
    {
        if ($this->dataDir === '') {
            return '';
        }
        return $this->dataDir . '/' . $subDir;
    }

    /**
     * Set database-backed settings overlay.
     *
     * @param array<string, mixed> $settings Associative array of settings
     */
    public function setDatabaseSettings(array $settings): void
    {
        $this->databaseSettings = $settings;
        $this->databaseSettingsLoaded = true;
    }

    /**
     * Whether this process has loaded the `app_settings` overlay. Until it has, every read of
     * a `store => db` key answers the registry default rather than the value the user saved.
     * A process logs its first lines, opening the database among them, before that load.
     */
    public function hasDatabaseSettings(): bool
    {
        return $this->databaseSettingsLoaded;
    }


    /**
     * Get a database setting value.
     *
     * @param string $key Setting key
     * @param mixed $default Default value if the setting is not set
     * @return mixed Setting value
     */
    public function getDatabaseSetting(string $key, mixed $default = null): mixed
    {
        return $this->databaseSettings[$key] ?? $default;
    }

    /**
     * Get a string database setting value.
     *
     * @param string $key Setting key
     * @param string $default Default value if the setting is not set
     * @return string Setting value
     */
    public function getStringSetting(string $key, string $default = ''): string
    {
        $value = $this->getDatabaseSetting($key, $default);
        if (is_string($value)) {
            return $value;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return $default;
    }

    /**
     * Get a boolean database setting value.
     *
     * @param string $key Setting key
     * @param bool $default Default value if the setting is not set
     * @return bool Setting value
     */
    public function getBoolSetting(string $key, bool $default = false): bool
    {
        $value = $this->getDatabaseSetting($key, $default);
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
        }

        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        return $default;
    }

    /**
     * Get an integer database setting value.
     *
     * @param string $key Setting key
     * @param int $default Default value if the setting is not set
     * @return int Setting value
     */
    public function getIntSetting(string $key, int $default = 0): int
    {
        $value = $this->getDatabaseSetting($key, $default);
        if (is_int($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        return $default;
    }

    // The registry-backed reads below are the drift-proof API.
    //
    // They read a registered setting key without ever naming its default. The fallback
    // comes from {@see SettingsRegistry}, the one declared home for it, so the reader
    // cannot drift from the catalog. Prefer these over get*Setting($key, <literal>) for any
    // key with a registry row, and a custom PHPStan rule enforces it. The
    // get*Setting getters stay for unregistered operational keys alone, covering
    // media_table.last_*, config_sync.* and the migration markers. Passing an
    // unregistered key here is a programmer error, and the registry helper throws
    // \LogicException.

    /** Read a registered string setting, defaulting to its registry value. */
    public function settingString(string $key): string
    {
        return $this->getStringSetting($key, SettingsRegistry::defaultFor($key));
    }

    /** Read a registered int setting, defaulting to its registry value. */
    public function settingInt(string $key): int
    {
        return SettingsRegistry::clampedInt($key, $this->getIntSetting($key, SettingsRegistry::defaultInt($key)));
    }

    /** Read a registered bool setting, defaulting to its registry value. */
    public function settingBool(string $key): bool
    {
        return $this->getBoolSetting($key, SettingsRegistry::defaultBool($key));
    }

    // The reads below are the registry-backed reads for config.json-owned keys.
    //
    // They are the counterpart to setting*() above and are not interchangeable with it.
    // Those resolve through the `app_settings` map, so reading a `store => file` key that
    // way returns its registry default no matter what config.json says, and says nothing,
    // because a missing key and a key whose value equals the default are indistinguishable
    // from the caller's side.
    //
    // That is not hypothetical. The whole `server.*` block once read through settingBool()
    // and settingInt(), which made every generated-Caddyfile knob inert and left worker
    // mode impossible to turn off. Its convergence test passed throughout, because the keys
    // were absent from config.json and the registry defaults happened to match what was
    // already rendered. A test can only catch that when the fixture sets a value differing
    // from the default, which is what CaddyfileSettingsFactoryTest does.
    //
    // Each of these refuses a database-backed key outright, so the mistake cannot be made
    // in the other direction either.

    /** Read a registered `store => file` string setting from config.json. */
    public function fileSettingString(string $key): string
    {
        $value = $this->fileSettingRaw($key);

        return $value === null ? SettingsRegistry::defaultFor($key) : trim(Cast::toString($value));
    }

    /** Read a registered `store => file` int setting from config.json. */
    public function fileSettingInt(string $key): int
    {
        $value = $this->fileSettingRaw($key);

        return $value === null ? SettingsRegistry::defaultInt($key) : Cast::toInt($value);
    }

    /** Read a registered `store => file` bool setting from config.json. */
    public function fileSettingBool(string $key): bool
    {
        $value = $this->fileSettingRaw($key);

        return $value === null ? SettingsRegistry::defaultBool($key) : Cast::toBool($value);
    }

    /**
     * A file-backed key holding a JSON list, with each text entry trimmed and the rest dropped. A
     * single string reads as a list of one, which is what a hand edit often writes.
     *
     * @return list<string>
     */
    public function fileSettingStringList(string $key): array
    {
        $value = $this->fileSettingRaw($key);
        $entries = is_string($value) ? [$value] : (is_array($value) ? $value : []);

        $list = [];
        foreach ($entries as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $list[] = trim($entry);
            }
        }

        return $list;
    }

    /**
     * The raw `global_config` value for a file-backed registered key, or null when the
     * document does not carry it (in which case the caller falls back to the registry).
     *
     * Reads {@see self::$jsonConfig}, which {@see self::refreshFromDocument()} keeps
     * current, so a config.json edit reaches a long-lived worker on its next request.
     *
     * @throws \LogicException when $key is not registered as `store => file`. Passing a
     *         database-backed key here is the inverse of the defect this API exists to
     *         prevent, and reads config.json for a value that lives in app_settings.
     */
    private function fileSettingRaw(string $key): mixed
    {
        $store = SettingsRegistry::storeFor($key);
        if ($store !== SettingsRegistry::STORE_FILE) {
            throw new \LogicException(sprintf(
                'Config::fileSetting*() is for config.json-owned keys, but "%s" is stored in "%s". '
                . 'Use settingString()/settingInt()/settingBool() for app_settings keys.',
                $key,
                $store,
            ));
        }

        $globalConfig = $this->jsonConfig['global_config'] ?? [];
        if (!is_array($globalConfig)) {
            return null;
        }

        return $globalConfig[$key] ?? null;
    }

    private function sanitizeScriptName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return '';
        }

        $sanitized = preg_replace('/[^a-zA-Z0-9._-]/', '-', $name);
        return trim((string) $sanitized, '-.');
    }
}
