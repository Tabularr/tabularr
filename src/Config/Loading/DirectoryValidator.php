<?php

declare(strict_types=1);

namespace App\Config\Loading;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Files\AppDirectories;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\PathAnswerProbe;
use App\Core\Files\PathAnswerProbeFactory;
use App\Core\Files\ServerMemoizedWriteProbe;
use App\Core\Files\TempPlacement;
use App\Core\Files\WriteProbeResult;
use App\Core\Files\WriteProbeStatus;
use App\Core\Lifecycle\LaunchLatch;
use App\Core\Logging\BootError;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathReachability;
use App\Core\Utils\SettingsPath;

/**
 * The boot-time configuration gate: it re-reads config.json, validates its structure,
 * creates the app-data directory tree, checks that configured directories and library paths
 * exist, and proves the app can write into each of its own directories by writing into it.
 *
 * It runs once, from the composition root {@see \App\Kernel\Bootstrap}, right after the real
 * Config is built. Loading here rather than through the cache-backed registries
 * deliberately avoids depending on the database, and therefore on the versioned cache,
 * before {@see \App\Core\Database\Migration\SchemaMigrator} has run.
 *
 * Failures are handled three ways.
 *
 * An unreadable or structurally invalid config.json is a fatal bootstrap error, so it
 * throws. This is the one sanctioned place to throw, and it crashes the CLI process or
 * returns a 500 on the web.
 *
 * A missing app-data directory comes back as a {@see Result} failure, already logged
 * through {@see BootError}, and the caller decides how fatal it is: a hard stop on the CLI
 * and a logged warning on the web.
 *
 * A missing library path is a logged warning alone. It is user media on a mount that may be
 * offline, and killing the process over it is what made a scan of a nonexistent path look
 * like a hang. See the comment on that check.
 *
 * An app directory that exists and cannot be written is a logged line and a stored verdict,
 * and never fatal. The app runs with a full library and no transcode directory, and refusing
 * to boot would take the Status page that names the fault down with it. The features that
 * need the directory refuse by name instead, reading what {@see writeProbes()} recorded.
 *
 * The library paths and the trash directory sit on the media storage, which may be a share
 * that does not answer. They are asked through a {@see PathAnswerProbe} first, and one that
 * stays silent for {@see SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS} is skipped with a
 * warning. Every process boots through here, a task worker before it marks its job started,
 * so a silent share otherwise holds every process at its start.
 *
 * The probe's child gets the same patience to start, not {@see SettingsRegistry::CHILD_START_SECONDS},
 * because every process start waits for it, a web worker's included, and the check decides
 * no more than a warning line. A child not started by then leaves the paths unchecked, which
 * is a notice, because a busy computer says nothing about the share.
 *
 * Every process of a start meets the same silence, so the first to claim it through a
 * {@see LaunchLatch} reports it at warning, which {@see \App\Kernel\Bootstrap} logs once the
 * logger exists and which becomes the one Events row. The rest write the same line at notice.
 */
final class DirectoryValidator
{
    /**
     * What the probe saw in each directory, keyed by the {@see AppDirectories::probed()}
     * label, for the one boot that just ran.
     *
     * It is held rather than stored, because this runs before the schema migrator and the
     * table the record goes in may not exist yet. {@see \App\Kernel\Bootstrap} reads it once
     * the migrator has run and hands it to
     * {@see \App\Core\Files\DirectoryWriteProbeRepository}.
     *
     * @var array<string, WriteProbeResult>
     */
    private array $writeProbes = [];

    private readonly PathAnswerProbe $pathAnswerProbe;

    private readonly LaunchLatch $launchLatch;

    private readonly ConfiguredMounts $configuredMounts;

    /** The silence this process claimed for its start, for the logger, or `''`. */
    private string $silenceWarning = '';

    public function __construct(
        private readonly DatabaseDirectoryPreflight $databaseDirectoryPreflight = new DatabaseDirectoryPreflight(),
        private readonly DirectoryWriteProbe        $directoryWriteProbe = new ServerMemoizedWriteProbe(),
        ?PathAnswerProbe                            $pathAnswerProbe = null,
        ?LaunchLatch                                $launchLatch = null,
        ?ConfiguredMounts                           $configuredMounts = null,
    ) {
        $this->pathAnswerProbe = $pathAnswerProbe ?? PathAnswerProbeFactory::forThisMachine();
        $this->launchLatch = $launchLatch ?? new LaunchLatch(AppDataRoot::runtimeDir() . '/launch-latches');
        $this->configuredMounts = $configuredMounts ?? new ConfiguredMounts();
    }

    /**
     * The warning naming the media paths this start found silent, when this process is the
     * one of its start that reports them, and `''` otherwise. The caller logs it once its
     * logger exists, and {@see validate()} has already written it when the boot is fatal.
     */
    public function silenceWarning(): string
    {
        return $this->silenceWarning;
    }

    /**
     * What this boot's probe found, keyed by label, empty before {@see validate()} has run.
     *
     * @return array<string, WriteProbeResult>
     */
    public function writeProbes(): array
    {
        return $this->writeProbes;
    }

    /**
     * @return Result<null> a success when everything required exists, and an
     *                      already-logged failure when a configured directory or library
     *                      path is missing
     */
    public function validate(Config $config): Result
    {
        $scriptName = $config->getScriptName();

        // Re-read config.json and validate its structure, failing fast on an invalid one.
        $documentResult = (new ConfigDocumentLoader())->load($config->getConfigJsonPath());
        if ($documentResult->isFailure()) {
            throw new \RuntimeException($documentResult->getMessage());
        }
        $document = $documentResult->getValue();

        $normalizer = new ConfigNormalizer();
        $connectionsResult = $normalizer->normalizeConnections((array) ($document['connections'] ?? []));
        if ($connectionsResult->isFailure()) {
            throw new \RuntimeException($connectionsResult->getMessage());
        }
        $librariesResult = $normalizer->normalizeLibraries((array) ($document['libraries'] ?? []), $connectionsResult->getValue(), missingConnections: null, keptBlankPaths: null);
        if ($librariesResult->isFailure()) {
            throw new \RuntimeException($librariesResult->getMessage());
        }
        foreach ($librariesResult->getValue() as $library) {
            if ($library->refusedPaths !== []) {
                BootError::log(Library::blankPathRefusal($library->id), $scriptName, 'WARNING');
            }
        }

        $this->createDataSubdirectories($config->getDataDir(), $scriptName);

        $hasFatal = false;

        // The database directory's filesystem is checked before anything opens SQLite, and
        // it is deliberately first. A CIFS or SMB database directory does not fail, it
        // hangs: the app creates a 0-byte database and never serves, with an empty log
        // directory and no error anywhere. See docs/PACKAGING.md "Keep the databases on local
        // storage". Every check below this one assumes a filesystem that answers.
        //
        // `bin/provision.php` runs the same check earlier for the container shape, where it
        // is the only place a refusal still reaches `docker logs`. This one covers the
        // .deb, the tarball, Windows and every CLI entry point.
        $finding = $this->databaseDirectoryPreflight->inspect($config->getDbDir());
        if ($finding !== null) {
            BootError::log($finding->message, $scriptName, $finding->refuses ? 'ERROR' : 'WARNING');
            $hasFatal = $finding->refuses;
        }

        // The database under its old file name alone is refused before the open that would
        // create an empty one beside it. The web start answers the same refusal before its
        // container exists, so this one stops a CLI run.
        $renamed = $this->databaseDirectoryPreflight->renamedDatabase(
            $config->getDbDir(),
            MainDatabase::fileName($config->runOptions()),
        );
        if ($renamed !== null) {
            BootError::log($renamed, $scriptName);
            $hasFatal = true;
        }

        // `temp_placement: custom` with no `temp_dir` is refused, and deliberately does not
        // fall back to the `<data root>/temp` default. That default is what this setting
        // exists to get away from, and reinstating it for a half-configured install would
        // put the person who went looking for the setting back on the slow path while
        // telling them nothing. Every task that produces a file would fail anyway, one at a
        // time, deep in a job log. Saying it once at boot is the same fact, delivered where
        // it can be acted on.
        if (TempPlacement::fromSetting($config->fileSettingString('temp_placement')) === TempPlacement::Custom
            && trim($config->fileSettingString('temp_dir')) === '') {
            BootError::log(
                'temp_placement is set to "custom" but temp_dir is empty. Set a folder in '
                . SettingsPath::Tasks->value . ', or set temp_placement back to "beside".',
                $scriptName,
            );
            $hasFatal = true;
        }

        $unanswered = $this->uncheckedMediaPaths($config, $librariesResult->getValue(), $scriptName);
        $notMounted = $this->unmountedAutomountPaths($config, $librariesResult->getValue(), $unanswered);

        // The explicit app directories, resolved, because the getters apply the data_dir
        // fallback. The list lives on AppDirectories, which is also what WritePolicy asks
        // whether a path belongs to the app, so there is one list rather than two.
        //
        // Each one is probed by writing into it rather than asked with `is_writable()`.
        // That call reports what the platform believes, which is not the question: on a
        // root-squashed NFS export it answers from the mode bits and says yes for a
        // directory this process cannot write. {@see DirectoryWriteProbe} carries the rest
        // of the reasoning.
        foreach (AppDirectories::probed($config) as $label => $dir) {
            if ($dir === '' || isset($unanswered[$dir])) {
                continue;
            }
            if (isset($notMounted[$dir])) {
                BootError::log(sprintf('%s folder did not mount: %s. %s', $label, LogText::path($dir), $notMounted[$dir]), $scriptName, 'WARNING');
                continue;
            }
            // A missing trash directory is a warning. It sits on the media filesystem, which
            // is the mount that goes away, and TrashLocations refuses each trash move with a
            // sentence naming it. A fatal error here would stop the CLI before it migrates and
            // leave the web UI on "Updating the database" for as long as the drive is away.
            // A folder Windows keeps this account out of reads as missing to PHP. It goes on to
            // the probe, which records the refusal, because the fix is a permission.
            if (!is_dir($dir) && !PathReachability::refusesAccess($dir)) {
                $isTrash = $label === 'Trash';
                BootError::log(sprintf('%s folder does not exist: %s', $label, LogText::path($dir)), $scriptName, $isTrash ? 'WARNING' : 'ERROR');
                $hasFatal = $hasFatal || !$isTrash;
                continue;
            }

            // The runtime directory holds the session files, which PHP refuses to read back
            // when another account owns them, so its probe also asks who owns what it wrote.
            $probe = $this->directoryWriteProbe->probe($dir, requireOwnership: $label === 'Runtime');
            $this->writeProbes[$label] = $probe;
            if ($probe->isWritable()) {
                continue;
            }
            if ($probe->status === WriteProbeStatus::NotOwned) {
                BootError::log(
                    sprintf(
                        '%s folder gives the files Tabularr creates to another account: %s. %s,'
                        . ' so PHP refuses the sign-in sessions kept there and they are kept in the'
                        . ' system temp folder instead. Export the share with anonuid and anongid'
                        . ' set to the account Tabularr runs as, or use a local data root, then restart.',
                        $label,
                        LogText::path($dir),
                        ucfirst($probe->detail),
                    ),
                    $scriptName,
                    'ERROR',
                );
                continue;
            }

            // The line survives the row. A headless CLI boot on a broken install leaves the
            // log and nothing else, and the row it would read is in a database the same
            // fault may have made unwritable.
            BootError::log(
                sprintf(
                    '%s folder is not writable: %s%s',
                    $label,
                    LogText::path($dir),
                    $probe->detail === '' ? '' : '. ' . $probe->detail,
                ),
                $scriptName,
                AppDirectories::isCritical($label) ? 'ERROR' : 'WARNING',
            );
        }

        // The library paths are user media and are never auto-created.
        //
        // A missing library path is a warning and never fatal. Setting $hasFatal here means
        // `exit(1)` from Bootstrap::initialize() on the CLI, before the container is built,
        // before TaskWorkerRunner installs its orphan-finalize shutdown guard, and before
        // anything knows a job exists. A task worker spawned for a library scan then dies
        // at boot having written one line to a per-job log nobody reads: the job stays
        // `starting` with worker_pid=0, the UI shows a scan in progress, and the only
        // symptom is that it never finishes. Every system task behaves the same way, not
        // only a scan.
        //
        // Media lives on mounts, and a mount can be offline, renamed, or belong to another
        // machine entirely, since a config.json copied from a Linux box still names Linux
        // paths. None of that is a reason the log pruner, the scheduler or the backup task
        // cannot run. For the one task it does concern, refusing belongs to the library
        // scan, where it can be reported as a failed run with the paths in the message. See
        // {@see \App\Library\Scanner\ScanScopeResolver}. The app data directories
        // above stay fatal, because they belong to the app and their absence does break the
        // process.
        $validatedPaths = [];
        foreach ($librariesResult->getValue() as $library) {
            foreach ($library->paths as $libraryPath) {
                $path = $libraryPath->path;
                if ($path === '' || isset($validatedPaths[$path]) || isset($unanswered[$path])) {
                    continue;
                }
                if (isset($notMounted[$path])) {
                    $validatedPaths[$path] = true;
                    BootError::log(sprintf('Library path did not mount: %s. %s', LogText::path($path), $notMounted[$path]), $scriptName, 'WARNING');
                    continue;
                }
                if (!is_dir($path)) {
                    // The reason matters more here than anywhere else. This line is what a
                    // headless CLI boot leaves behind, and saying a path does not exist,
                    // over a mapped network drive, sends the reader looking for a deleted
                    // folder that was never deleted. See {@see PathReachability}. The scan's
                    // record of the shares it saw mounted is in the database, which this check
                    // runs before, so a folder missing below one that exists is left to the
                    // library scan, which reads that record and names a share that is away.
                    $reason = PathReachability::explain($path, mountsUnknown: true);
                    BootError::log(
                        sprintf(
                            'Library path %s: %s%s',
                            PathReachability::refusesAccess($path) ? 'cannot be opened' : 'does not exist',
                            LogText::path($path),
                            $reason === '' ? '' : '. ' . $reason,
                        ),
                        $scriptName,
                        'WARNING',
                    );
                    continue;
                }
                $validatedPaths[$path] = true;
            }
        }

        if ($hasFatal) {
            // A fatal boot stops before the logger takes the warning, so it is written here.
            if ($this->silenceWarning !== '') {
                BootError::log($this->silenceWarning, $scriptName, 'WARNING');
                $this->silenceWarning = '';
            }

            return Result::fileNotFoundFailure('One or more required folders or library paths are missing.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Folders validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The media paths this boot leaves unchecked, because their storage did not answer or the
     * child that asks did not start, as a set, after one line naming them.
     *
     * The trash directory is asked first, because it is checked first. A silent path stops
     * the asking, so the paths after it are unchecked too.
     *
     * @param list<\App\Config\Model\Library> $libraries
     * @return array<string, true>
     */
    private function uncheckedMediaPaths(Config $config, array $libraries, string $scriptName): array
    {
        $patience = SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS;
        $answers = $this->pathAnswerProbe->await(
            self::mediaPaths($config, $libraries),
            $patience,
            static fn(string $path, float $silentSeconds): bool => false,
            $patience,
        );
        if ($answers->unchecked !== []) {
            BootError::log(sprintf(
                'This start skipped checking %s, because the process that asks whether they answer did not start within %s.',
                implode(', ', array_map(LogText::path(...), $answers->unchecked)),
                DurationFormatter::measuredWords($patience),
            ), $scriptName, 'NOTICE');

            return array_fill_keys($answers->unchecked, true);
        }
        $silent = $answers->unanswered;
        if ($silent === []) {
            return [];
        }

        // The paths after the silent one answered nothing, because the asking stopped, so the
        // sentence says why they are named rather than leave them reading as silent too.
        $first = array_shift($silent);
        $message = sprintf(
            '%s did not answer within %s, so this start skipped checking it.',
            LogText::path($first),
            DurationFormatter::measuredWords(SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS),
        );
        if ($silent !== []) {
            $message .= sprintf(
                ' It also skipped %s, because it checks the paths one after another and stops at the first that does not answer.',
                ListWords::joined(array_map(LogText::path(...), $silent)),
            );
        }
        if ($this->launchLatch->claim('silent-media-paths ' . implode("\n", [$first, ...$silent]))) {
            $this->silenceWarning = $message;
        } else {
            BootError::log($message, $scriptName, 'NOTICE');
        }

        return array_fill_keys([$first, ...$silent], true);
    }

    /**
     * The trash directory and the library paths, the paths on media storage this boot checks.
     *
     * @param list<\App\Config\Model\Library> $libraries
     * @return list<string>
     */
    private static function mediaPaths(Config $config, array $libraries): array
    {
        $paths = [];
        $trash = AppDirectories::probed($config)['Trash'] ?? '';
        if ($trash !== '') {
            $paths[] = $trash;
        }
        foreach ($libraries as $library) {
            foreach ($library->paths as $libraryPath) {
                if ($libraryPath->path !== '') {
                    $paths[] = $libraryPath->path;
                }
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * The media paths under an automount still idle after the probe asked them, each with
     * the sentence that says so. The probe's question mounts the share, so a point still idle
     * failed to mount, and every further question would ask systemd for another mount. Five
     * failed starts in 10 s stop the automount, and the share stays away after its server returns.
     *
     * @param list<\App\Config\Model\Library> $libraries
     * @param array<string, true> $unanswered
     * @return array<string, string>
     */
    private function unmountedAutomountPaths(Config $config, array $libraries, array $unanswered): array
    {
        $notMounted = [];
        foreach (self::mediaPaths($config, $libraries) as $path) {
            if (isset($unanswered[$path])) {
                continue;
            }
            $point = $this->configuredMounts->idleAutomountCovering($path);
            if ($point !== null) {
                $notMounted[$path] = 'The share mounted on demand at ' . LogText::path($point) . ' did not mount when this start asked for it,'
                    . ' so this start skipped checking it. Check that its server is up.';
            }
        }

        return $notMounted;
    }

    private function createDataSubdirectories(string $dataDir, string $scriptName): void
    {
        if ($dataDir === '') {
            return;
        }

        $dirs = [$dataDir];
        foreach ([...AppDirectories::DATA_SUBDIRS, ...AppDataRoot::HAND_FILLED_FOLDERS] as $sub) {
            $dirs[] = $dataDir . '/' . $sub;
        }

        foreach ($dirs as $dir) {
            if (is_dir($dir)) {
                continue;
            }
            if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
                BootError::log(sprintf('Failed to create folder: %s', LogText::path($dir)), $scriptName, 'WARNING');
            }
        }
    }
}
