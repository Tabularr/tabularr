<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\FailureCause;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\StepStages;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tools\Provisioning\OcrModel;
use App\Tools\Provisioning\OcrModelInstaller;
use App\Tools\Provisioning\OcrModelSet;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolInstaller;
use App\Tools\Provisioning\ToolInventory;
use App\Tools\Provisioning\ToolPackage;
use Override;

/**
 * Downloads and installs one pinned external tool package, or every one of them, or a set of the
 * Tesseract language models, which {@see OcrModelInstaller} downloads.
 *
 * This is the task behind the Install button on Settings, Media Tools. The same
 * {@see ToolInstaller} runs from `bin/install-tool.php` during setup.exe, and that is the
 * point: three entry points, one installer, one idea of what "installed" means. Nothing
 * here coordinates with the other two, because it does not have to. The installer is
 * idempotent, activation is an atomic rename, and the marker is written last.
 *
 * The cache bump below is not housekeeping.
 * {@see \App\Core\Process\ToolAvailability} caches all six tool locations under
 * `CONFIG_GLOBAL`, a namespace that is otherwise only ever bumped by a config.json write.
 * A tool that appears on disk changes no setting, so without the bump below the freshly
 * installed binary stays invisible. The settings row keeps saying "Not on PATH", the
 * health list keeps warning, and every task keeps refusing pre-flight, until something
 * unrelated happens to write config.json. The install would look like it did nothing.
 *
 * It is bumped here rather than inside the installer because the installer is used by the
 * boot-free CLI, which has no database and therefore no version store.
 *
 * That is affordable only because of when the CLI runs. `post-install.ps1` installs the
 * checked tools before it starts the service, so there is no process alive to cache a "not
 * installed" verdict and the app probes fresh on its first request. The step used to run
 * after post-install returned, once the service was up, which on an upgrade left an
 * already-open browser tab free to poison a long-lived worker's cache with a miss that
 * nothing would ever clear. If that ordering is ever revisited, this bump is the reason it
 * cannot be.
 */
class InstallExternalToolsSystemTask implements ExecutableTask
{
    /**
     * Install every media tool this machine installs, which is FFmpeg, MediaInfo, and MKVToolNix
     * on Windows. It is the default because the button that offers "all" is the one a user with
     * none of the three wants, and naming no package is the only way to say it. dovi_tool and the
     * speech language model are installed only by their own names.
     */
    public const string ALL_PACKAGES = '';

    public function __construct(
        private readonly ToolInstaller       $toolInstaller,
        private readonly ToolDownloadCatalog $catalog,
        private readonly ToolInventory       $inventory,
        private readonly VersionedCache      $cache,
        private readonly ByteFormatter       $byteFormatter,
        private readonly LoggerInterface     $logger,
        private readonly ResultHandler       $resultHandler,
        private readonly TaskDeadline $deadline,
        private readonly OcrModelInstaller $ocrModels,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        $requested = $this->requestedPackage($context);
        if ($requested instanceof OcrModelSet) {
            return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($requested === false) {
            return Result::invalidArgumentFailure(
                'Unknown package: '
                . Cast::toString($context->getConfig()['package'] ?? ''),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // dovi_tool and the speech language model install on every system that has a build of
        // them, and the media tools only on Windows, because a package manager provides them
        // everywhere else.
        if ($requested === null ? $this->inventory->mediaToolsInstalledOnThisHost() === [] : !$this->inventory->installsOnThisHost($requested)) {
            return Result::invalidArgumentFailure(
                ($requested === null || $requested->isMediaTool()
                    ? 'Tabularr installs FFmpeg, MediaInfo, and MKVToolNix only on Windows. Install them with your package manager instead.'
                    : LogText::name($requested->label()) . ' has no build for this machine, so Tabularr cannot install it here.'),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $requested = $this->requestedPackage($context);
        if ($requested === false) {
            return Result::invalidArgumentFailure('Unknown package.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        if ($requested instanceof OcrModelSet) {
            return $this->installModels($requested, $reporter);
        }

        $packages = $requested === null ? $this->inventory->mediaToolsInstalledOnThisHost() : [$requested];
        $this->logger->debug('execute: jobId=' . $context->getJobId()
            . ' packages=' . count($packages), LogCategory::forClass(self::class));

        $installed = [];
        $skipped = [];
        $systemProvided = [];
        $failures = [];
        $failureLevel = LogLevel::Notice;
        // Whether every failure so far is one only the internet explains.
        $onlyInternet = true;
        $step = 0;
        $total = count($packages);
        $steps = StepStages::declare(array_map(static fn(ToolPackage $package): string => $package->label(), $packages), $reporter);

        foreach ($packages as $package) {
            $stopped = $this->deadline->runLimitFailure();
            if ($stopped !== null) {
                return $stopped;
            }

            $download = $this->catalog->find($package);
            if ($download === null) {
                continue;
            }
            $base = (int) (($step / $total) * 100);
            $span = (int) (100 / $total);
            $step++;

            // "Install Everything Missing" must not install what is not missing. Discovery
            // prefers a managed copy over anything on PATH, so downloading here would
            // shadow the user's own install. On a machine where all three came from their
            // own installers the button would fetch 68 MB and take over three working
            // tools while its label said "missing".
            //
            // This applies in all-mode alone. A named package is an explicit request for a
            // managed copy, which is what that button is for when the user's own copy is
            // broken, and refusing it would leave the user no way to say so.
            if ($requested === null && $this->inventory->status($package)->isProvidedBySystem()) {
                $systemProvided[] = $package->label();
                $steps->leftOut('Provided by this system');
                $reporter->emit(
                    'running',
                    $base + $span,
                    $package->label() . ' is already provided by this system, so it was skipped.',
                    null,
                    'info',
                );
                continue;
            }

            $reporter->emit('running', max(1, $base), sprintf(
                'Installing %s %s (%s)...',
                $package->label(),
                $download->version,
                $this->byteFormatter->format($download->totalBytes()),
            ), null, 'info');

            $result = $this->toolInstaller->install(
                $download,
                $this->progressReporter($reporter, $package, $base, $span),
            )->log($this->resultHandler, __METHOD__);

            if ($result->isFailure()) {
                $failures[] = $result->getLogLevel() === LogLevel::Notice
                    ? ReaderMessage::of($result)
                    : $package->label() . ': ' . ReaderMessage::of($result);
                if ($result->getLogLevel() !== LogLevel::Notice) {
                    $failureLevel = LogLevel::Error;
                }
                $onlyInternet = $onlyInternet && $result->getFailureReason() === FailureCause::Internet;
                $steps->failed(ReaderMessage::of($result));
                $reporter->emit('running', $base + $span, $package->label() . ' failed: ' . ReaderMessage::of($result), null, 'warning');
                continue;
            }

            // A no-op is the installer saying the pinned version is already there. It is a
            // success, and reporting it as one is what makes "install all three" safe to
            // press with two of them already present.
            //
            // This reads getStatus() rather than isNoOp() because the isFailure() guard
            // above narrows the type past `never`, so PHPStan reads a later isNoOp() as
            // impossible. It is the same workaround, for the same reason, as
            // AbstractBatchProcessor.
            if ($result->getStatus() === ResultStatus::NoOp) {
                $skipped[] = $package->label();
                $steps->leftOut('Already up to date');
                $reporter->emit('running', $base + $span, $package->label() . ' is already up to date.', null, 'info');
                continue;
            }

            $installed[] = $package->label() . ' ' . $download->version;
            $steps->done($download->version);
            $reporter->emit('running', $base + $span, 'Installed ' . $package->label() . ' ' . $download->version . '.', null, 'info');
        }

        // This runs only when something landed. A bump costs every worker its whole
        // CONFIG_GLOBAL cache, and a run that installed nothing changed nothing to see.
        if ($installed !== []) {
            $this->cache->bump(CacheNamespace::CONFIG_GLOBAL)->log($this->resultHandler, __METHOD__);
        }

        if ($failures !== []) {
            $message = $failureLevel === LogLevel::Notice
                ? implode(' ', $failures)
                : 'Tool install finished with failures. ' . self::sentences($failures);
            $reporter->emit('failed', 100, $message, null, 'error');

            if ($onlyInternet) {
                return Result::runtimeFailure($message, $failureLevel)
                    ->withCategory(LogCategory::forClass(self::class))
                    ->withFailureReason(FailureCause::Internet);
            }

            return Result::runtimeFailure($message, $failureLevel)->withCategory(LogCategory::forClass(self::class));
        }

        // The tools installed of those checked are the run's count, which the results bar shows.
        $outcome = new SystemTaskOutcome(
            $this->summary($installed, $skipped, $systemProvided),
            count: new SystemTaskCount(count($installed), count($installed) + count($skipped) + count($systemProvided), 'tool', 'tools', 'installed'),
        );

        return Result::successWithObject(
            $outcome,
            $outcome->terminalMessage(),
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Downloads the Tesseract language models of one set, which is what the Tesseract button and
     * the Other Subtitle Languages button install. Tesseract's program comes from the system on
     * every platform, so the Tesseract button installs its English model alone.
     *
     * @return Result<TaskOutcome|null>
     */
    private function installModels(OcrModelSet $set, TaskProgressReporter $reporter): Result
    {
        $models = $this->ocrModels->models($set);
        $missingBefore = count($this->ocrModels->missing($set));
        $bytes = array_sum(array_map(static fn(OcrModel $model): int => $model->bytes, $models));
        $reporter->emit('running', 1, sprintf('Installing %s (%s)...', $set->downloadName(), $this->byteFormatter->format($bytes)), null, 'info');
        $last = -1;
        $result = $this->ocrModels->install($set, function (int $received, int $expected) use ($reporter, $set, &$last): void {
            $percent = $expected > 0 ? (int) ($received / $expected * 100) : 0;
            if ($percent === $last) {
                return;
            }
            $last = $percent;
            $reporter->emit('running', min(99, max(1, $percent)), sprintf(
                'Downloading %s: %s of %s.',
                $set->downloadName(),
                $this->byteFormatter->format($received),
                $this->byteFormatter->format($expected),
            ), null, 'debug');
        })->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $missingAfter = count($this->ocrModels->missing($set));
            $reporter->emit('failed', 100, FailedRunLine::of('The install of ' . $set->downloadName(), self::partialInstall(count($models), $missingBefore - $missingAfter, $missingAfter), 'Install External Tools', $result), null, 'error');

            return $result;
        }
        $summary = $result->getStatus() === ResultStatus::NoOp
            ? 'Tool install completed: ' . $set->alreadyInstalled() . '.'
            : 'Tool install completed: installed ' . $set->downloadName() . '.';

        return Result::successWithObject(new SystemTaskOutcome($summary), $summary)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What a failed install of a model set left, after "so": no model changed, or how many models
     * of the set it installed before it stopped, because the models it finished stay installed and
     * Install downloads only the rest.
     */
    private static function partialInstall(int $models, int $installed, int $left): string
    {
        if ($installed <= 0) {
            return 'no model changed';
        }

        return $installed . ' of its ' . $models . ' models ' . ($installed === 1 ? 'was' : 'were')
            . NameMark::fromStars(' installed, and *Install* downloads ') . ($left === 1 ? 'the other' : 'the other ' . $left);
    }

    /**
     * The package this run asked for. It returns a case, null for "all", or false for a
     * value that names nothing. A set of Tesseract models is asked for by its own name, and
     * `tesseract` names the English set, because Tabularr installs no program of Tesseract.
     *
     * It returns false rather than throwing or swallowing an error because a mistyped
     * package must fail the run loudly. Installing all three instead, with no word to the
     * caller, would be a 68 MB surprise, and installing none would report success over
     * work that never happened.
     */
    private function requestedPackage(TaskExecutionContext $context): ToolPackage|OcrModelSet|false|null
    {
        $raw = trim(Cast::toString($context->getConfig()['package'] ?? self::ALL_PACKAGES));
        if ($raw === self::ALL_PACKAGES) {
            return null;
        }
        $set = OcrModelSet::tryFrom($raw);
        if ($set !== null) {
            return $set;
        }

        return ToolPackage::tryFrom($raw) ?? false;
    }

    /**
     * Turn byte counts into progress the user can watch, without flooding the reporter.
     *
     * Every emit is a database write plus a Mercure publish, and curl calls back on every
     * buffer. Reporting only when the whole-number percent inside this package's slice
     * moves caps a 34 MB download at one update per percent of the overall bar.
     * It may also move back, when a continued file failed its check and is downloaded again.
     *
     * @return callable(int, int): void
     */
    private function progressReporter(
        TaskProgressReporter $reporter,
        ToolPackage $package,
        int $base,
        int $span,
    ): callable {
        $last = -1;

        return function (int $received, int $expected) use ($reporter, $package, $base, $span, &$last): void {
            if ($expected <= 0) {
                return;
            }

            $percent = $base + (int) (($received / $expected) * $span);
            if ($percent === $last) {
                return;
            }
            $last = $percent;

            $reporter->emit('running', min(99, max(1, $percent)), sprintf(
                'Downloading %s: %s of %s.',
                $package->label(),
                $this->byteFormatter->format($received),
                $this->byteFormatter->format($expected),
            ), null, 'debug');
        };
    }

    /**
     * The closing sentence. It keeps three outcomes apart because they mean different
     * things to the reader.
     *
     * "Already up to date" is about a managed copy this app installed. "Already provided by
     * this system" is about one it deliberately did not touch. Folding the second into the
     * first would tell a user their managed install is current when there is no managed
     * install at all. Each part starts with a tool's name, which keeps its own first letter, so
     * dovi_tool stays dovi_tool at the start of the sentence.
     *
     * @param list<string> $installed
     * @param list<string> $skipped
     * @param list<string> $systemProvided
     */
    private function summary(array $installed, array $skipped, array $systemProvided): string
    {
        $parts = [];
        if ($installed !== []) {
            $parts[] = ListWords::joined($installed) . (count($installed) === 1 ? ' is' : ' are') . ' new';
        }
        if ($skipped !== []) {
            $parts[] = ListWords::joined($skipped) . (count($skipped) === 1 ? ' was' : ' were') . ' up to date already';
        }
        if ($systemProvided !== []) {
            $parts[] = ListWords::joined($systemProvided) . (count($systemProvided) === 1 ? ' comes' : ' come') . ' with this system';
        }

        return $parts === [] ? '' : implode(', ', $parts) . '.';
    }

    /**
     * Each failed package's text as a sentence of its own, so a failure that ends its sentence,
     * as the one that asks for bzip2 does, gets no second period.
     *
     * @param list<string> $failures
     */
    private static function sentences(array $failures): string
    {
        return implode(' ', array_map(
            static fn(string $failure): string => preg_match('/[.!?]$/', $failure) === 1 ? $failure : $failure . '.',
            $failures,
        ));
    }
}
