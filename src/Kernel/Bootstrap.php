<?php

declare(strict_types=1);

namespace App\Kernel;

use App\Backup\BackupService;
use App\Backup\LandingBackup;
use App\Backup\PendingConfigRestore;
use App\Backup\PendingRestoreReport;
use App\Backup\RestoreSettlement;
use App\Backup\StoppedBackups;
use App\Config\AppDataRoot;
use App\Config\Cli\CliArgsParser;
use App\Config\Cli\OptionSpecRegistry;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Config\Loading\DirectoryValidator;
use App\Config\Migration\AppRootKeyMigration;
use App\Config\Migration\LibraryMediaServersMigration;
use App\Config\Migration\LibraryReadOnlyMigration;
use App\Config\Migration\MediaManagerScanRequestsMigration;
use App\Config\Migration\MediaServerScanRequestsMigration;
use App\Config\Migration\MercureLegacyKeyMigration;
use App\Config\Migration\RestoreMonitoringMigration;
use App\Config\Migration\RetiredConfigKeysMigration;
use App\Config\Model\MountMap;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\DatabaseDamageMarker;
use App\Core\Database\DatabaseDamageWatch;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\DatabaseFileInspection;
use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\DatabaseFileState;
use App\Core\Database\DatabaseLook;
use App\Core\Database\DatabaseOpenedRecord;
use App\Core\Database\DatabaseStartupCheck;
use App\Core\Database\DatabaseUnavailable;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\FreshBuildFailure;
use App\Core\Database\Migration\MigrationCoordinator;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\MigrationStatus;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\SharedCopyGuard;
use App\Core\Database\Migration\SharedCopyWatch;
use App\Core\Database\NewDatabaseConsent;
use App\Core\Database\ReplaceableDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteFileSwap;
use App\Core\DevDatabaseOverride;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Files\AppDirectories;
use App\Core\Files\AppStorageVerdict;
use App\Core\Files\DirectoryWriteProbeRepository;
use App\Core\Files\RefusedAppDirectoryLine;
use App\Core\Files\WriteProbeKind;
use App\Core\Files\WriteProbeResult;
use App\Core\Lifecycle\InstallShape;
use App\Core\Lifecycle\LaunchLatch;
use App\Core\Logging\ErrorVisibility;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\SystemTimezone;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Kernel\Definitions\BackupDefinitions;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Kernel\Definitions\CoreDefinitions;
use App\Kernel\Definitions\LibraryDefinitions;
use App\Kernel\Definitions\MediaInfoDefinitions;
use App\Kernel\Definitions\MediaManagerDefinitions;
use App\Kernel\Definitions\MediaProcessingDefinitions;
use App\Kernel\Definitions\MediaServerDefinitions;
use App\Kernel\Definitions\MetadataProviderDefinitions;
use App\Kernel\Definitions\RealtimeDefinitions;
use App\Kernel\Definitions\TasksDefinitions;
use App\Kernel\Definitions\UpdatesDefinitions;
use App\Kernel\Definitions\WebDefinitions;
use App\Scheduling\DatabaseOptimizeExpediter;
use DI\Container;
use DI\ContainerBuilder;
use DI\DependencyException;
use DI\NotFoundException;

class Bootstrap
{
    private bool $isInitialized = false;
    private ?Container $container = null;
    private ?Config $config = null;

    /**
     * Whether a pending schema migration is handed to a detached runner instead of being
     * applied inline. {@see \App\Web\WebKernel} sets it. A CLI entry point leaves it false,
     * because a `bin/` script has nobody to show a progress page to and does the work
     * directly, and because bin/migrate.php is the runner.
     */
    private bool $deferMigrations = false;

    /**
     * What this boot's write probe saw in each app directory, keyed by its
     * {@see \App\Core\Files\AppDirectories::probed()} label.
     *
     * {@see buildContainer()} probes, and {@see initialize()} stores, because the table the
     * record goes in is created by the schema migrator that runs between them. It is
     * emptied once stored, so a re-entry after a deferred migration does not write the same
     * verdict twice.
     *
     * @var array<string, WriteProbeResult>
     */
    private array $directoryWriteProbes = [];

    /**
     * The warning naming this start's silent media paths, when this process is the one that
     * reports them, held from the validator until the logger exists.
     */
    private string $silenceWarning = '';

    /** Whether the last {@see initialize()} stopped at a database below the migration floor. */
    private bool $databaseRefused = false;

    /** Why the last {@see initialize()} stopped before opening a database, or null. */
    private ?DatabaseUnavailable $databaseUnavailable = null;

    /**
     * Why the last {@see initialize()} held a worktree's preview away from the shared database
     * copy, before anything opened it, or null. See {@see SharedCopyGuard}.
     */
    private ?string $sharedCopyRefusal = null;

    /**
     * What a started worker asks at each request about the shared database copy, or null when
     * this code is not held on its data root, as on every install. See {@see SharedCopyWatch}.
     */
    private ?SharedCopyWatch $sharedCopyWatch = null;

    /** The reason this process last logged for an unavailable database, so a worker logs it once. */
    private string $reportedUnavailable = '';

    /** Whether a boot ends at a look at the database files, which only the recovery script asks for. */
    private bool $looksOnly = false;

    /** What the last {@see initialize()} saw when it only looked, or null. */
    private ?DatabaseLook $databaseLook = null;

    /**
     * @param array<string, mixed> $customConfig
     * @param string|null $configJsonPath An override path to config.json, for tests. It
     *                                     defaults to the active config.json resolved by
     *                                     {@see AppDataRoot}.
     * @return Config
     * @throws DependencyException
     * @throws NotFoundException
     */
    public function initialize(array $customConfig = [], ?string $configJsonPath = null): Config
    {
        if ($this->isInitialized && !$this->clearedWrongTooNewState() && !$this->sharedCopyFellBehind()) {
            return $this->config ?? throw new \LogicException('Config not available after initialization.');
        }

        // A container may already exist even though initialization has not completed. A
        // deferred pending migration returns early below, leaving the latch unset so the next
        // request re-enters here and finishes the boot once the runner is done. Re-entering
        // must not mean re-building. In worker mode the gate page and its status poll would
        // otherwise construct a fresh container, and re-open the database the migration is
        // rewriting, on every request until it clears.
        if ($this->container === null) {
            $this->buildContainer($customConfig, $configJsonPath);
        }

        // These are locals because the build above guarantees both and the property types
        // cannot say so. buildContainer() is a separate method, so its assignments do not
        // narrow `$this->container` and `$this->config` here the way inline ones do.
        $container = $this->container ?? throw new \LogicException('Container not available after build.');
        $config = $this->config ?? throw new \LogicException('Config not available after build.');

        // Nothing has opened a database yet, and nothing below may until this passes. A file
        // SQLite refuses would otherwise boot into a fresh-database build and a page of 500s,
        // and a missing file on a used install into an empty library. `isInitialized` stays
        // unset, so the next request asks again and a fixed file is picked up without a restart.
        if ($this->looksOnly) {
            $this->databaseLook = $this->lookAtDatabaseFiles($container, $config);

            return $config;
        }
        // A worktree's code on a data root whose marker names another checkout, the main
        // checkout's root, stops here when its schema steps are not develop's or the copy is newer
        // than its code, before the file check below, which may apply a parked restore or set a
        // damaged runtime.db aside in the shared root. Nothing is written, so the next request
        // asks again, and only the page, or a command's log and exit code, says why.
        $sharedCopyGuard = $this->resolve($container, SharedCopyGuard::class);
        $this->sharedCopyWatch ??= $sharedCopyGuard->watch(
            AppDataRoot::resolve(),
            AppDataRoot::programRoot(),
            self::databasePaths($config)[0],
            MainDatabase::configuredPathFor($config),
        );
        $this->sharedCopyRefusal = $this->sharedCopyWatch?->refusal($sharedCopyGuard);
        if ($this->sharedCopyRefusal !== null) {
            if (self::isRealCli()) {
                $this->resolve($container, LoggerInterface::class)->error($this->sharedCopyRefusal, LogCategory::forClass(self::class));
                exit(1);
            }

            return $config;
        }

        $unavailable = $this->checkDatabaseFiles($container, $config);
        $this->databaseUnavailable = $unavailable;
        if ($unavailable !== null) {
            // The recovery page and the log show local times, as the app does.
            $this->applyLocalTimezone();
            $this->reportUnavailableDatabase($container, $unavailable);
            if (self::isRealCli()) {
                exit(1);
            }

            return $config;
        }

        // A database a newer version wrote stops the web start here, before anything opens it,
        // because the restore offer moves that file aside, and Windows refuses to move a file a
        // connection holds. `isInitialized` stays unset, so each request looks again, and a
        // restored database is picked up without a restart.
        $this->databaseRefused = false;
        if ($this->deferMigrations && $this->refuseNewerDatabase($container, $config)) {
            return $config;
        }

        // Schema migration. The web tier does not run this inline. Under FrankenPHP worker
        // mode boot happens before frankenphp_handle_request(), so a migrating process is not
        // accepting connections: the browser gets a hang or a refused connection with no way
        // to learn why, and a long migration is exposed to the same worker-startup grace kill
        // that the comment below gives as the reason the music sweeps moved out of boot. Under
        // `php -S` the first request hangs instead. Either way the one thing the user cannot
        // get is an explanation.
        //
        // So when WebKernel defers migrations, a pending migration is handed to a detached
        // bin/migrate.php and this returns early, before the backfills and the hydrator, each
        // of which reads tables the migration is about to change. `isInitialized` is not set,
        // so the next request re-enters here and completes the boot once the runner has
        // finished. The gate in WebKernel::dispatchRequest() serves the progress page
        // meanwhile.
        if ($this->deferMigrations) {
            $coordinator = $this->resolve($container, MigrationCoordinator::class);
            if ($coordinator->isPending()) {
                $coordinator->handOff();

                return $config;
            }
        }

        $this->isInitialized = true;
        try {
            return $this->finishStart($container, $config);
        } catch (\Throwable $stopped) {
            // The latch goes back, so the next request runs the start again and meets the same
            // reason. A start left marked as finished would serve every later request without
            // the stored settings, because the hydrator at its end never ran.
            $this->isInitialized = false;

            throw $stopped;
        }
    }

    /**
     * The part of {@see initialize()} that reads and writes the database: the schema migrator,
     * the config.json steps, the settings hydrator, and the reports that follow them.
     *
     * Every step is safe to run again, because a start that stops in here runs it again in full.
     *
     * @throws DependencyException
     * @throws NotFoundException
     */
    private function finishStart(Container $container, Config $config): Config
    {
        $migrator = $this->resolve($container, SchemaMigrator::class);
        $migrator->migrate();
        $refusal = $migrator->refusal();
        $buildFailure = $migrator->buildFailure();
        if ($buildFailure !== null) {
            // `isInitialized` goes back, so the next request builds it once there is space.
            $this->isInitialized = false;
            $unavailable = self::databaseNotBuilt(MainDatabase::pathFor($config), $buildFailure);
            $this->databaseUnavailable = $unavailable;
            $this->applyLocalTimezone();
            $this->reportUnavailableDatabase($container, $unavailable);
            if (self::isRealCli()) {
                exit(1);
            }

            return $config;
        }
        $migration = $this->resolve($container, MigrationState::class)->read();
        if ($migration->status->needsAction() && self::isRealCli()) {
            $message = $refusal ?? ($migration->error !== ''
                ? $migration->error
                : 'The database schema is incompatible with this version of Tabularr.');
            $this->resolve($container, LoggerInterface::class)->error($message, LogCategory::forClass(self::class));
            exit(1);
        }

        // A database below the floor or from a newer release ends the boot here, because
        // everything below reads its tables and their schema is not this release's. The gate
        // serves every request.
        if ($refusal !== null) {
            $this->databaseRefused = true;
            $this->reportRefusedDatabase($container, $refusal);
            $this->reportSilentMediaPaths($container);

            return $config;
        }

        // The database exists now, so a later start that finds it missing knows it was lost
        // rather than never built. A choice to start a new one is used up by it. A build that
        // failed, as on a full disk, leaves both as they were, so the next start tries again.
        if ($migrator->isCurrent()) {
            $this->resolve($container, DatabaseOpenedRecord::class)->record(MainDatabase::pathFor($config));
            $this->resolve($container, NewDatabaseConsent::class)->clear();
        }

        // The boot probe's verdicts, stored now that the table they go in exists. The probe
        // itself ran in buildContainer(), because that is where the app directories are
        // checked and where a broken one has to be logged, and the migrator that creates
        // runtime.directory_write_probes runs only here.
        //
        // A failure to store is logged and nothing more. The features that read the record
        // treat a path with no row as allowed, so an install whose runtime database will not
        // take the write keeps working, and the boot line above already said what the probe
        // saw.
        $this->recordDirectoryWriteProbes($container, $config);

        $this->reportSilentMediaPaths($container);

        // A schema upgrade is something the user can see happened, and this is the one place
        // that knows one just did.
        $upgrade = $migrator->upgradeAnnouncement();
        if ($upgrade !== null) {
            $this->resolve($container, EventRecorder::class)
                ->record(EventType::DatabaseUpgraded, $upgrade);
            // The backup the update made before its first step waits beside the database, because
            // nothing could move files before the schema was current. It goes into the backup
            // folder now and counts toward the backups kept.
            $this->resolve($container, BackupService::class)->takeInWaitingBackups();
        }

        // This finishes a restore that had to be split across a restart. On Windows
        // MainDatabase's constructor swaps the database in, but the libraries and
        // connections that belong with it live in config.json and need a container to apply.
        // It costs one is_file() on every other boot. It runs after the migrator, because
        // applying them writes the `libraries` and `connections` tables and a restored backup
        // can be a schema behind. See PendingConfigRestore.
        $this->resolve($container, PendingConfigRestore::class)->applyIfPending()
            ->log($this->resolve($container, ResultHandler::class), __METHOD__);

        // A backup stopped by a kill, a service stop, or an upgrade left its row at `creating`,
        // and a version before the working folder left the half file a restore offered. The
        // start settles each such row once no backup runs, all but those whose whole file needs
        // the integrity check, which the background runner reads at its own start. See
        // StoppedBackups.
        $this->resolve($container, StoppedBackups::class)->settle(checkFiles: false)
            ->log($this->resolve($container, ResultHandler::class), __METHOD__);

        $this->resolve($container, MediaServerScanRequestsMigration::class)->run()
            ->log($this->resolve($container, ResultHandler::class), __METHOD__);

        $this->resolve($container, MediaManagerScanRequestsMigration::class)->run()
            ->log($this->resolve($container, ResultHandler::class), __METHOD__);

        $this->resolve($container, RestoreMonitoringMigration::class)->run()
            ->log($this->resolve($container, ResultHandler::class), __METHOD__);

        // This deletes the retired mercure_publisher_key and mercure_subscriber_key pair from
        // config.json, moving the value into the jwt key first on the rare install where only
        // the legacy one is populated. It is guarded by the key's own presence rather than a
        // marker row, so it is a single document read on every boot past the first.
        //
        // It runs before the hydrator, and that is load-bearing on the boot that promotes.
        // $config was built from config.json before this ran, so it still holds the empty jwt
        // key. The migration writes the promoted value to the file and bumps CONFIG_GLOBAL,
        // and ConfigSettingsHydrator::hydrate() below is what pulls that document back into
        // the live Config object. Move this after the hydrator and the promoted key does not
        // reach Config on this boot at all.
        //
        // That matters because MercureSettings is a per-process static memo, in
        // App\Kernel\Definitions\RealtimeDefinitions. It is built once from whatever Config
        // holds at first resolution, and never rebuilt however many times the hydrator re-runs
        // afterwards. bin/run.php resolves CliTaskRunner immediately after cli_boot() returns,
        // and MercureSettings is constructor-injected there, so the memo is taken from the
        // Config this method hands back. Get the order wrong and that process signs with no
        // publisher key for its entire life, because CliTaskRunner's own hydrate() refreshes
        // Config but cannot rebuild the settings already frozen above it. A web worker is no
        // safer, only racier: it re-hydrates per request, but whichever request publishes
        // first takes the memo. Pinned by
        // {@see \Tests\Unit\Kernel\BootstrapMigrationOrderTest}.
        $this->resolve($container, MercureLegacyKeyMigration::class)->run()
            ->log($this->resolve($container, ResultHandler::class), __METHOD__);

        // This records `library_read_only: false` in a config.json written before the key
        // existed, so an upgrade keeps writing the user's files while a new install, which
        // gets the key from the template, starts read only. It is guarded by the key's own
        // absence rather than a marker row, so it is a single document read on every boot
        // past the first.
        //
        // It runs before the hydrator for the reason the Mercure migration does: Config was
        // built from config.json before this wrote to it, and the hydrator is what pulls the
        // write back into the live object. Hydrate first and every read on this boot returns
        // the read-only registry default, which refuses every file change the install was
        // doing yesterday.
        $this->resolve($container, LibraryReadOnlyMigration::class)->run()
            ->log($this->resolve($container, ResultHandler::class), __METHOD__);

        // This writes `media_servers` into every library path that lacks it, from the retired
        // opt-out flag, the retired list, or the files each media server already lists. It is
        // guarded by the key's own absence, so it is a single document read on every boot past
        // the first. It runs after the schema migrator, because it reads `mediaserver_files`,
        // and before the hydrator, so this boot reads the lists it wrote.
        $this->resolve($container, LibraryMediaServersMigration::class)->run()
            ->log($this->resolve($container, ResultHandler::class), __METHOD__);

        // This deletes the retired server.app_root from config.json. Nothing reads the key,
        // so its place in the order is free, and it sits with the other config.json steps.
        $this->resolve($container, AppRootKeyMigration::class)->run()
            ->log($this->resolve($container, ResultHandler::class), __METHOD__);

        // This deletes the retired server.admin_port and mercure_public_host from config.json.
        // Nothing reads either key, so this sits with the other config.json steps too.
        $this->resolve($container, RetiredConfigKeysMigration::class)->run()
            ->log($this->resolve($container, ResultHandler::class), __METHOD__);

        // Database-backed settings are hydrated into Config so a task worker respects settings
        // such as tasks.default_check_file_use and mediainfo_workers.
        $hydrateResult = $this->resolve($container, ConfigSettingsHydrator::class)->hydrate($config);
        $hydrateResult->log($this->resolve($container, ResultHandler::class), __METHOD__);

        // A step that rebuilt a table left its old pages inside a database file, and only a
        // VACUUM gives them back. This brings the weekly Optimize Databases schedule to the
        // next time its own time of day comes round, 00:30 as seeded, rather than running one
        // here, because a VACUUM chained onto an upgrade is the lock landing at the worst
        // moment. It is asked on every boot, because
        // a runtime.db upgrade makes no announcement, and it returns at once below the
        // threshold, which is every boot without an upgrade and every ordinary upgrade. The
        // slot is read in general.timezone, so this follows the hydrator.
        $freedBytes = $migrator->upgradeFreedBytes();
        if ($freedBytes > 0) {
            $this->resolve($container, DatabaseOptimizeExpediter::class)
                ->expediteAfterUpgrade($freedBytes)
                ->log($this->resolve($container, ResultHandler::class), __METHOD__);
        }

        // The reporting half of the split restore above, plus the schedule realignment the
        // in-place path does inline. It runs after the config apply, because the report counts
        // the `libraries` and `connections` rows that apply writes, and after the hydrator,
        // because the realignment reads general.timezone. See PendingRestoreReport.
        $this->resolve($container, PendingRestoreReport::class)->promoteIfPending()
            ->log($this->resolve($container, ResultHandler::class), __METHOD__);

        return $config;
    }

    /**
     * The build half of {@see initialize()}, covering runtime ini and timezone setup, argv
     * parsing, the container itself, the authoritative {@see Config}, and directory
     * validation. It is split out so a request arriving while a migration is deferred can
     * re-enter initialize() without paying for or redoing any of it.
     *
     * @param array<string, mixed> $customConfig
     */
    private function buildContainer(array $customConfig, ?string $configJsonPath): void
    {
        // The connection types come first, because the directory validator and every
        // config.json read below ask which types exist.
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);

        $this->applyDevelopmentDatabaseOverride();
        $this->applyLocalTimezone();

        // It is off for the web until config.json says otherwise, as ErrorVisibility explains.
        // WebRuntimeBootstrapper applies the live value per request, so a development_mode
        // toggle does not wait for a worker restart.
        ErrorVisibility::applyBootDefault();

        // argv is parsed up front, before the container exists, with the standalone CLI
        // parser, rather than by constructing a throwaway preliminary Config to reach its
        // parseArgs(). The authoritative Config, with the real script name, is built into the
        // container below.
        //
        // Under PHPUnit the argv belongs to the test runner, carrying options such as
        // --testsuite and --filter, which must not be parsed as application options, so
        // parsing is skipped entirely in that case.
        /** @var string[] $rawArgv */
        $rawArgv = $GLOBALS['argv'] ?? [];
        $isRunningTests = self::isRunningTests();

        $cliArguments = [];
        if (!$isRunningTests) {
            $scriptName = basename((string) ($rawArgv[0] ?? 'script'), '.php');
            if ($scriptName === '') {
                $scriptName = PHP_SAPI === 'cli' ? 'script' : 'web';
            }
            $mountMap = $this->loadMountMap($configJsonPath ?? AppDataRoot::configJsonPath());
            $cliArguments = (new CliArgsParser(new OptionSpecRegistry(), $mountMap))->parse($rawArgv, $scriptName);
        }

        $builder = new ContainerBuilder();
        $builder->addDefinitions($this->getDefinitions());
        $container = $builder->build();

        $container->set(Config::class, function () use ($cliArguments, $customConfig, $configJsonPath) {
            // A null path lets Config resolve the active config.json through AppDataRoot.
            return new Config($cliArguments, $configJsonPath, programArguments: $customConfig);
        });
        $config = $this->resolve($container, Config::class);

        // This creates the app-data directory tree and validates the configured directories
        // and library paths. It runs once here, at the composition root. A missing required
        // directory is a hard stop on a real CLI invocation and a logged warning on the web,
        // and it never exits while running under PHPUnit.
        //
        // A config.json it refuses throws, and the container is kept only after it passed, so
        // the next initialize() builds again and refuses for the same reason.
        $directoryValidator = new DirectoryValidator();
        $dirValidation = $directoryValidator->validate($config);
        $this->directoryWriteProbes = $directoryValidator->writeProbes();
        // The same verdicts, held for /api/health, which may not read the database to learn them.
        $container->set(AppStorageVerdict::class, AppStorageVerdict::fromBootProbes($this->directoryWriteProbes));
        $this->container = $container;
        $this->config = $config;
        $this->silenceWarning = $directoryValidator->silenceWarning();
        if ($dirValidation->isFailure() && !$isRunningTests && PHP_SAPI === 'cli') {
            exit(1);
        }
    }

    /**
     * Hands this boot's app-directory write probes to the repository that keeps them.
     *
     * The buffer is cleared whether or not the write worked, because a probe is about the
     * moment it ran. A worker that re-enters initialize() after a deferred migration is a
     * later moment, and re-storing this one would date the row wrong.
     */
    private function recordDirectoryWriteProbes(Container $container, Config $config): void
    {
        $probes = $this->directoryWriteProbes;
        $this->directoryWriteProbes = [];
        if ($probes === []) {
            return;
        }

        $paths = AppDirectories::probed($config);
        $repository = $this->resolve($container, DirectoryWriteProbeRepository::class);
        $resultHandler = $this->resolve($container, ResultHandler::class);
        $previousResult = $repository->all()->log($resultHandler, __METHOD__);
        $previous = $previousResult->isSuccess() ? $previousResult->getValue() : [];

        foreach ($probes as $label => $probe) {
            $path = $paths[$label] ?? '';
            if ($path === '') {
                continue;
            }
            // The Events row, once per change of verdict rather than once per process.
            $line = RefusedAppDirectoryLine::for(
                $previous[PathNormalizer::normalize($path)] ?? null,
                $path,
                $probe,
                InstallShape::current(),
            );
            if ($line !== null) {
                $this->resolve($container, LoggerInterface::class)->warning($line, LogCategory::forClass(self::class));
            }
            // A start leaves the record out while another process holds runtime.db, so it
            // never waits out the whole busy timeout for each folder before its first page.
            $repository->record($path, WriteProbeKind::App, $probe, unlessBusy: true)
                ->log($resultHandler, __METHOD__);
        }
    }

    /**
     * The one report of this start's silent media paths, through the logger so that it is
     * an Events row. The validator wrote it already if the boot was fatal.
     */
    private function reportSilentMediaPaths(Container $container): void
    {
        if ($this->silenceWarning === '') {
            return;
        }

        $this->resolve($container, LoggerInterface::class)->warning($this->silenceWarning, LogCategory::forClass(self::class));
        $this->silenceWarning = '';
    }

    /**
     * Runs {@see DatabaseStartupCheck} on this configuration's two database files, and on a
     * pass watches both for damage reported later by a failed query.
     */
    private function checkDatabaseFiles(Container $container, Config $config): ?DatabaseUnavailable
    {
        [$mainPath, $runtimePath] = self::databasePaths($config);

        // A restore parked for this start is swapped in before the check opens the file, and the
        // database it replaces is backed up first. The check's read-only open holds the outgoing
        // `-wal`, so a swap another worker thread ran during it would be refused, and one it ran
        // while this thread opened the file would lose the outgoing database's committed pages.
        // Once the outgoing database is backed up and nobody else holds it, the parked file's
        // sequences rise above every id given out while it waited. Its runs ended when it was parked.
        $pending = SqliteFileSwap::applyPending(
            $mainPath,
            function (string $dbPath) use ($container, $runtimePath): Result {
                $taken = $this->resolve($container, LandingBackup::class)->take($dbPath);
                if ($taken->isSuccess()) {
                    $settled = RestoreSettlement::settleParked($dbPath, $runtimePath);
                    if ($settled->isFailure()) {
                        $this->resolve($container, LoggerInterface::class)->warning(
                            'The restore waiting for this start could not be checked against the IDs given out meanwhile. '
                            . $settled->getMessage(),
                            LogCategory::forClass(self::class),
                        );
                    }
                }

                return $taken;
            },
        );
        if ($pending !== null) {
            // Every process that starts beside the app finds a waiting restore's database open, so
            // that line is a notice, and Settings → Status shows the restore meanwhile.
            $this->resolve($container, LoggerInterface::class)->log(
                $pending->isFailure() && $pending->getLogLevel() !== LogLevel::Notice ? LogLevel::Warning : LogLevel::Notice,
                $pending->getMessage(),
                LogCategory::forClass(self::class),
            );
        }

        $unavailable = $this->resolve($container, DatabaseStartupCheck::class)
            ->run($mainPath, $runtimePath);
        if ($unavailable === null) {
            DatabaseDamageWatch::watch(
                [$mainPath, $runtimePath],
                $this->resolve($container, DatabaseDamageMarker::class),
                $config->getScriptName(),
            );
        }

        return $unavailable;
    }

    /** Runs {@see DatabaseStartupCheck::look()} on this configuration's two database files. */
    private function lookAtDatabaseFiles(Container $container, Config $config): DatabaseLook
    {
        [$mainPath, $runtimePath] = self::databasePaths($config);

        return $this->resolve($container, DatabaseStartupCheck::class)
            ->look($mainPath, $runtimePath);
    }

    /** Why the start waits at a new database it could not build. */
    private static function databaseNotBuilt(string $path, FreshBuildFailure $failure): DatabaseUnavailable
    {
        $state = $failure->isFullDisk(dirname($path)) ? DatabaseFileState::DiskFull : DatabaseFileState::NotBuilt;

        return new DatabaseUnavailable(new DatabaseFileInspection($path, $state, $failure->message), offersChoices: false);
    }

    /** @return array{string, string} The main database's path and runtime.db's. */
    private static function databasePaths(Config $config): array
    {
        $mainPath = MainDatabase::pathFor($config);

        return [$mainPath, dirname($mainPath) . '/' . RuntimeDatabase::DB_FILE_NAME];
    }

    /**
     * Says why this start stopped before opening a database, at error from a command and from
     * the first process of the launch, and at notice from every other one. A web worker asks
     * on every request, so it says each reason once.
     */
    private function reportUnavailableDatabase(Container $container, DatabaseUnavailable $unavailable): void
    {
        if ($this->reportedUnavailable === $unavailable->message()) {
            return;
        }
        $this->reportedUnavailable = $unavailable->message();

        $logger = $this->resolve($container, LoggerInterface::class);
        if (self::isRealCli() || (new LaunchLatch(AppDataRoot::runtimeDir() . '/launch-latches'))->claim('database-unavailable')) {
            $logger->error($unavailable->message(), LogCategory::forClass(self::class));

            return;
        }

        $logger->notice($unavailable->message(), LogCategory::forClass(self::class));
    }

    /**
     * Says why this start waits at the migration gate, at warning from the first process of
     * the launch and at notice from every other one, so the reason appears once.
     */
    private function reportRefusedDatabase(Container $container, string $refusal): void
    {
        $logger = $this->resolve($container, LoggerInterface::class);
        if ((new LaunchLatch(AppDataRoot::runtimeDir() . '/launch-latches'))->claim('database-refused-at-migration-gate')) {
            $logger->warning($refusal, LogCategory::forClass(self::class));

            return;
        }

        $logger->notice($refusal, LogCategory::forClass(self::class));
    }

    /** Whether this process is a CLI entry point rather than the test runner. */
    private static function isRealCli(): bool
    {
        return PHP_SAPI === 'cli' && !self::isRunningTests();
    }

    /**
     * Whether PHPUnit owns this process and its command line. Only the script's file name is
     * matched, because a checkout or install folder may carry the word, and a CLI run from it
     * would otherwise skip every hard stop.
     */
    private static function isRunningTests(): bool
    {
        /** @var string[] $rawArgv */
        $rawArgv = $GLOBALS['argv'] ?? [];

        return defined('PHPUNIT_COMPOSER_INSTALL')
            || in_array('--version', $rawArgv, true)
            || str_contains(basename((string) ($rawArgv[0] ?? '')), 'phpunit');
    }

    /**
     * Reads the client and server mount topology from config.json for the CLI parser, which
     * runs before the container, and therefore before {@see Config}, exists. Config resolves
     * the same section independently, so the pre-config CLI path and the post-config services
     * share one source of truth. A config.json that cannot be read here is not fatal, because
     * Config fails loudly moments later, so this falls back to the built-in default mapping.
     */
    private function loadMountMap(string $configJsonPath): MountMap
    {
        $documentResult = (new ConfigDocumentLoader())->load(
            $configJsonPath,
            AppDataRoot::seedTemplatePath() ?? __DIR__ . '/../Config/.config.json.template',
        );
        if ($documentResult->isFailure()) {
            return ConfigNormalizer::normalizeMountMap(null);
        }

        $pathMappings = $documentResult->getValue()['path_mappings'] ?? null;
        $clientMounts = is_array($pathMappings) ? ($pathMappings['client_mounts'] ?? null) : null;
        $clientFilesystem = is_array($pathMappings) ? ($pathMappings['client_filesystem'] ?? null) : null;

        return ConfigNormalizer::normalizeMountMap($clientMounts, $clientFilesystem);
    }

    /**
     * Type-safe container resolution.
     *
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private function resolve(Container $c, string $id): object
    {
        /** @var T */
        return $c->get($id);
    }

    /**
     * The full DI definition map, merged from every source in {@see definitionSources()}. The
     * sources carry disjoint keys, which DefinitionProvidersTest enforces, so merge order does
     * not affect the result.
     *
     * @return array<string, mixed>
     */
    private function getDefinitions(): array
    {
        return array_merge(...array_values($this->definitionSources()));
    }

    /**
     * Detects the server's OS timezone through {@see SystemTimezone} and applies it to PHP's
     * date functions, so every call to date() and DateTime in the app reflects local time
     * rather than whatever date.timezone php.ini sets, which is often UTC in a Docker image.
     * Log lines and Mercure event timestamps are what this is read from.
     */
    private function applyLocalTimezone(): void
    {
        date_default_timezone_set(SystemTimezone::detect());
    }

    private function applyDevelopmentDatabaseOverride(): void
    {
        DevDatabaseOverride::apply();
    }

    /**
     * Every registered DI definition key, as a fully qualified class name.
     *
     * A container smoke test uses it to eagerly resolve every definition and catch bad wiring
     * before it reaches a detached worker, so the method has callers outside this class.
     *
     * @return string[]
     */
    public function definitionKeys(): array
    {
        $keys = array_keys($this->getDefinitions());
        sort($keys);

        return $keys;
    }

    /**
     * The definition arrays that {@see getDefinitions()} merges, keyed by a readable label.
     *
     * It is exposed so {@see \Tests\Unit\Kernel\DefinitionProvidersTest} can detect a key that
     * two sources both define. {@see array_merge()} lets the later source win, shadowing the
     * earlier definition with no warning, which the flat {@see definitionKeys()} list cannot
     * reveal.
     *
     * There is one entry per domain provider under {@see \App\Kernel\Definitions}, and the
     * collision guard fires when two providers define the same key. See
     * docs/CODING_STANDARDS.md "Dependency Injection".
     *
     * @return array<string, array<string, mixed>> The definitions per label.
     */
    public function definitionSources(): array
    {
        return [
            'backup'           => BackupDefinitions::definitions(),
            'connections'      => ConnectionsDefinitions::definitions(),
            'core'             => CoreDefinitions::definitions(),
            'mediainfo'        => MediaInfoDefinitions::definitions(),
            'library'          => LibraryDefinitions::definitions(),
            'mediamanager'     => MediaManagerDefinitions::definitions(),
            'mediaserver'      => MediaServerDefinitions::definitions(),
            'mediaprocessing'  => MediaProcessingDefinitions::definitions(),
            'metadataprovider' => MetadataProviderDefinitions::definitions(),
            'realtime'         => RealtimeDefinitions::definitions(),
            'tasks'            => TasksDefinitions::definitions(),
            'updates'          => UpdatesDefinitions::definitions(),
            'web'              => WebDefinitions::definitions(),
        ];
    }

    /**
     * Hands a pending migration to a detached runner rather than applying it during boot.
     *
     * {@see \App\Web\WebKernel} calls it before its first {@see initialize()}. It is separate
     * from the `$customConfig` argument because that array becomes application configuration,
     * and this is a statement about how the composition root itself behaves.
     */
    public function deferMigrationsToRunner(bool $defer = true): void
    {
        $this->deferMigrations = $defer;
    }

    /** Whether the last {@see initialize()} returned early because a migration is pending. */
    public function migrationPending(): bool
    {
        return $this->deferMigrations && !$this->isInitialized && $this->container !== null
            && $this->databaseUnavailable === null && !$this->databaseRefused && $this->sharedCopyRefusal === null;
    }

    /**
     * Why the last {@see initialize()} held a worktree's preview away from the shared database
     * copy, or null. The caller then answers with the page that says why and starts nothing.
     */
    public function sharedCopyRefusal(): ?string
    {
        return $this->sharedCopyRefusal;
    }

    /**
     * Records a database a newer version wrote as refused, from a read-only look at its schema,
     * and says whether it did. The state file is written and the refusal reported only when the
     * state changes, because a held start looks again at every request.
     */
    private function refuseNewerDatabase(Container $container, Config $config): bool
    {
        $mainPath = self::databasePaths($config)[0];
        $schema = $this->resolve($container, DatabaseFileInspector::class)->inspectWithoutTrace($mainPath)->schemaVersion ?? 0;
        if ($schema <= SchemaMigrator::SCHEMA_VERSION) {
            return false;
        }

        $this->databaseRefused = true;
        $state = $this->resolve($container, MigrationState::class);
        $snapshot = $state->read();
        if ($snapshot->status !== MigrationStatus::TooNew || $snapshot->currentVersion !== $schema) {
            $state->markTooNew($schema, SchemaMigrator::SCHEMA_VERSION)->log($this->resolve($container, ResultHandler::class), __METHOD__);
            $this->reportRefusedDatabase($container, SchemaMigrator::newerSchemaRefusal($schema, $mainPath));
        }

        return true;
    }

    /**
     * Asks the shared database copy's watch again at a started worker's request, and says whether
     * this process's start must run again because the copy is older than this code.
     *
     * A worker starts once, so the copy on a data root that holds the shared-copy marker can change
     * under it: the main checkout can bring it past a worktree's code, which the watch then holds,
     * and a person can swap in an older copy. The start then runs again, as it does after
     * {@see clearedWrongTooNewState()}, with every connection reopened, so the copy is brought up
     * the way the worker's own start would bring it up, and a worktree's code only when develop has
     * every one of its steps. A root without the marker has no watch, so an install pays nothing.
     */
    private function sharedCopyFellBehind(): bool
    {
        if ($this->sharedCopyWatch === null || $this->container === null) {
            return false;
        }
        $this->sharedCopyRefusal = $this->sharedCopyWatch->refusal($this->resolve($this->container, SharedCopyGuard::class));
        if ($this->sharedCopyRefusal !== null || !$this->sharedCopyWatch->isBehind()) {
            return false;
        }

        // Notice, because a copy swapped in on a development machine's shared root is no fault.
        $this->resolve($this->container, LoggerInterface::class)->notice(sprintf(
            'The database copy is at an older schema than this code\'s v%d, as a copy swapped in while Tabularr runs can be, so Tabularr brings it up before it serves it: %s',
            SchemaMigrator::SCHEMA_VERSION,
            $this->config === null ? '' : self::databasePaths($this->config)[0],
        ), LogCategory::forClass(self::class));
        $this->isInitialized = false;
        $this->resolve($this->container, DatabaseEpoch::class)->bump()
            ->log($this->resolve($this->container, ResultHandler::class), __METHOD__);
        $this->resolve($this->container, ReplaceableDatabase::class)->reopenIfReplaced();

        return true;
    }

    /**
     * Clears a `too_new` migration state that the database on disk contradicts, and says whether
     * this process's start must run again.
     *
     * The gate holds every request while the state file says `too_new`, and a started worker
     * never runs the migrator again, which is what clears a stale state at a start. So a state
     * written wrongly, as a worker once wrote it after a restore through a connection to the file
     * the restore had replaced, held the app at 503 until someone deleted the file. The header
     * read here is the one {@see refuseNewerDatabase()} makes, read-only and leaving no trace, and
     * it runs only while the state says `too_new`, so a healthy request pays one `is_file()`.
     *
     * The start runs again when it was the one that stopped at the newer schema, because it then
     * ended before the settings hydrator, and when the schema is older than this version's,
     * because the database then needs its update. Every connection reopens first, so the start
     * reads the file that is on disk now and not one it held before.
     */
    private function clearedWrongTooNewState(): bool
    {
        if ($this->container === null || $this->config === null) {
            return false;
        }
        $state = $this->resolve($this->container, MigrationState::class);
        if ($state->read()->status !== MigrationStatus::TooNew) {
            return false;
        }
        $mainPath = self::databasePaths($this->config)[0];
        $schema = $this->resolve($this->container, DatabaseFileInspector::class)->inspectWithoutTrace($mainPath)->schemaVersion;
        if ($schema === null || $schema > SchemaMigrator::SCHEMA_VERSION || $schema < SchemaMigrator::MIN_SUPPORTED_VERSION) {
            return false;
        }

        $state->clear();
        $this->resolve($this->container, LoggerInterface::class)->warning(sprintf(
            'The migration state said a newer version of Tabularr wrote the database, but this version reads it at schema v%d, so the state was cleared and Tabularr serves it: %s',
            $schema,
            LogText::path($mainPath),
        ), LogCategory::forClass(self::class));
        if (!$this->databaseRefused && $schema === SchemaMigrator::SCHEMA_VERSION) {
            return false;
        }

        $this->isInitialized = false;
        $this->databaseRefused = false;
        $this->resolve($this->container, DatabaseEpoch::class)->bump()
            ->log($this->resolve($this->container, ResultHandler::class), __METHOD__);
        $this->resolve($this->container, ReplaceableDatabase::class)->reopenIfReplaced();

        return true;
    }

    /**
     * A container for the restore offer while config.json comes from a newer version.
     *
     * It is kept apart from this process's own, because the next start builds that one from the
     * settings file the offer puts back. Its Config reads the newer document only for the folders
     * it names, and nothing in it opens a database until a person confirms the restore. It takes
     * the options the caller gives {@see initialize()}, so a web request's restore logs to the
     * log file and prints nothing, because what a request prints is sent ahead of its answer.
     *
     * @param array<string, mixed> $customConfig
     */
    public function restoreOfferContainer(array $customConfig): Container
    {
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        $this->applyLocalTimezone();
        $builder = new ContainerBuilder();
        $builder->addDefinitions($this->getDefinitions());
        $container = $builder->build();
        $container->set(Config::class, static fn(): Config => new Config($customConfig, null, readsNewerSchema: true));

        return $container;
    }

    /**
     * Why the last {@see initialize()} stopped before opening a database, or null. The caller
     * then serves the recovery page and starts nothing that reads the database.
     */
    public function databaseUnavailable(): ?DatabaseUnavailable
    {
        return $this->databaseUnavailable;
    }

    /**
     * Ends {@see initialize()} at a look at the database files, so bin/restore-backup.php can
     * say what is wrong with them and repair them.
     *
     * Such a process never opens the main database. It applies no parked restore, migrates
     * nothing, and sets no damaged runtime.db aside, so a command that refuses or only lists
     * leaves both files as they are.
     */
    public function lookAtDatabaseOnly(): void
    {
        $this->looksOnly = true;
    }

    /** What the last {@see initialize()} saw after {@see lookAtDatabaseOnly()}, or null. */
    public function databaseLook(): ?DatabaseLook
    {
        return $this->databaseLook;
    }

    /**
     * Whether the last {@see initialize()} stopped at a database below the floor or from a
     * newer release. The caller then starts nothing that reads the database.
     */
    public function databaseRefused(): bool
    {
        return $this->databaseRefused;
    }

    /**
     * Whether the last {@see initialize()} stopped at a database a newer version wrote before
     * anything opened it. The caller then answers without the request pipeline, whose first step
     * opens the database, as it answers for an unavailable one.
     */
    public function newerDatabaseRefused(): bool
    {
        return $this->databaseRefused && !$this->isInitialized;
    }

    public function getContainer(): Container
    {
        // The check is keyed on the container existing rather than on isInitialized. A
        // deferred migration leaves the latch unset so the next request retries the full boot,
        // and keying on the latch rebuilds the whole container on this call, once per gated
        // request, for a container that is already there.
        if ($this->container === null) {
            $this->initialize();
        }
        return $this->container ?? throw new \LogicException('Container not available after initialization.');
    }
}
