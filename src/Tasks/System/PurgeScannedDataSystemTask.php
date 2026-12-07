<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\LibraryDataPurger;
use App\Library\Libraries\LibraryRemoval;
use App\Library\Libraries\LibraryRepository;
use App\Library\Services\WorkFolderService;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRunOptions;
use Override;

/**
 * Purge Scanned Data for one library, one library path, a work folder, or the orphaned files,
 * which Settings → Libraries and Settings → Database start once a person confirms the purge.
 *
 * The purge runs here rather than in the request, because a library's purge takes minutes and
 * {@see LibraryDataPurger} deletes it a batch at a time so its memory stays the size of a batch.
 * It conflicts with every task that writes the rows of a scan or a connection, so no scan of
 * the library runs while its purge does. A launch may ask to remove the library, the path, or
 * the work folder once the purge succeeds, because the purge finds a library's files through
 * the library's own paths, and a removal before it would leave them with nothing to resolve by.
 *
 * A run stopped partway leaves every title it had not reached whole, and a second run of the
 * same scope finishes it. See docs/MEDIA_IDENTITY.md "The one destructive path".
 */
final class PurgeScannedDataSystemTask implements ExecutableTask
{
    /** What a launch may remove once the purge succeeds. */
    public const string REMOVE_LIBRARY = 'library';
    public const string REMOVE_PATH = 'path';
    public const string REMOVE_WORK_FOLDER = 'work-folder';

    /** The share of the progress bar the files take, with the titles after them. */
    private const int FILES_PERCENT = 85;

    public function __construct(
        private readonly LibraryDataPurger $purger,
        private readonly LibraryRemoval $removal,
        private readonly WorkFolderService $workFolders,
        private readonly LibraryRepository $libraries,
        private readonly LibraryStatisticsCache $statistics,
        private readonly RunOptions $runOptions,
        private readonly ResultHandler $resultHandler,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly TaskOptionApplier $optionApplier,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        $applied = $this->optionApplier->apply([], $context->getConfig())->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            return $applied;
        }

        return $this->refusal() ?? Result::success();
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $applied = $this->optionApplier->apply([], $context->getConfig())->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            return $applied;
        }
        $refusal = $this->refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        if ($this->runOptions->isDryRun()) {
            return Result::dryRunNoOp('Purge Scanned Data deletes nothing during a dry run.');
        }

        $libraryId = $this->libraryId();
        $path = $this->path();
        $what = $this->scopeName($libraryId, $path);
        $reporter->emit('running', 1, 'Finding the scanned data of ' . $what . '.', null, 'info');
        $stopped = false;
        $progress = static function (string $step, int $done, int $total) use ($reporter, &$stopped): bool {
            $percent = $step === 'files'
                ? max(1, intdiv($done * self::FILES_PERCENT, max(1, $total)))
                : self::FILES_PERCENT + intdiv($done * (99 - self::FILES_PERCENT), max(1, $total));
            $reporter->emit('running', $percent, $step === 'files'
                ? sprintf('Removed %s of %s.', CountFormatter::format($done), CountFormatter::withNoun($total, 'file', 'files'))
                : sprintf('Removed %s of %s.', CountFormatter::format($done), CountFormatter::withNoun($total, 'title', 'titles')), null, 'info');
            $stopped = $reporter->isCancelRequested();

            return !$stopped;
        };
        $purged = match (true) {
            $libraryId > 0 => $this->purger->purgeByLibrary($libraryId, $progress),
            $path !== ''   => $this->purger->purgeByPath($path, $progress),
            default        => $this->purger->purgeOrphanedFiles($progress),
        };
        $purged->log($this->resultHandler, __METHOD__);
        if ($purged->isFailure()) {
            return $purged;
        }
        /** @var array{files_deleted: int, titles_deleted: int} $counts */
        $counts = $purged->getValue();
        $libraryId > 0 ? $this->statistics->invalidate($libraryId) : $this->statistics->markAllStale()->log($this->resultHandler, __METHOD__);

        $removed = '';
        if (!$stopped) {
            $removal = $this->removeAfterPurge();
            if ($removal->isFailure()) {
                $message = sprintf(
                    'The scanned data of %s was purged, but the %s itself could not be removed: %s',
                    $what,
                    $this->removalNoun(),
                    ReaderMessage::of($removal),
                );

                return Result::runtimeFailure($message, LogLevel::Warning)->withCause($removal)->withCategory(LogCategory::forClass(self::class));
            }
            $removed = $removal->getValue();
        }

        $sentence = $this->sentence($what, $counts, $stopped, ReaderMessage::of($purged)) . $removed;

        return Result::successWithObject(new SystemTaskOutcome($sentence), $sentence, LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Removes what the launch asked to remove once the purge succeeded, and says so.
     *
     * @return Result<string> the sentence that follows the purge's
     */
    private function removeAfterPurge(): Result
    {
        $key = $this->option('remove_key', SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_REMOVE_KEY);
        $removed = match ($this->thenRemove()) {
            self::REMOVE_LIBRARY     => $this->removal->removeLibrary($key),
            self::REMOVE_PATH        => $this->removal->removePath($key, $this->path()),
            self::REMOVE_WORK_FOLDER => $this->workFolders->forget($key),
            default                  => null,
        };
        if ($removed === null) {
            return Result::successWithString('', '', LogLevel::Debug);
        }
        $removed->log($this->resultHandler, __METHOD__);
        if ($removed->isFailure()) {
            return $removed;
        }

        return Result::successWithString(' The ' . $this->removalNoun() . ' was removed.', '', LogLevel::Debug);
    }

    /**
     * The closing sentence of a run.
     *
     * @param array{files_deleted: int, titles_deleted: int} $counts
     */
    private function sentence(string $what, array $counts, bool $stopped, string $nothingReason): string
    {
        $removed = CountFormatter::withNoun($counts['files_deleted'], 'file', 'files') . ' and ' . CountFormatter::withNoun($counts['titles_deleted'], 'title', 'titles');
        if ($stopped) {
            return 'The purge of ' . $what . ' stopped after it removed ' . $removed . '. Purge it again to remove the rest.';
        }
        if ($counts['files_deleted'] === 0 && $counts['titles_deleted'] === 0) {
            return $nothingReason !== '' ? rtrim($nothingReason, '.') . '.' : 'There was no scanned data of ' . $what . ' to purge.';
        }

        return 'Purged the scanned data of ' . $what . ': ' . $removed . '.';
    }

    /** What the run purges, in the words its sentences use. */
    private function scopeName(int $libraryId, string $path): string
    {
        if ($libraryId > 0) {
            $name = $this->libraries->loadNameMap()[$libraryId] ?? '';

            return $name === '' ? 'the library' : LogText::name($name);
        }

        return $path !== '' ? LogText::path($path) : 'the orphaned files';
    }

    /** The noun for what the launch removes after the purge. */
    private function removalNoun(): string
    {
        return match ($this->thenRemove()) {
            self::REMOVE_LIBRARY     => 'library',
            self::REMOVE_WORK_FOLDER => 'work folder',
            default                  => 'path',
        };
    }

    /** @return Result<never>|null the refusal of a launch that names no scope, or more than one */
    private function refusal(): ?Result
    {
        $scopes = ($this->libraryId() > 0 ? 1 : 0) + ($this->path() !== '' ? 1 : 0) + ($this->orphanedFiles() ? 1 : 0);
        if ($scopes !== 1) {
            return Result::invalidArgumentFailure('Purge Scanned Data needs one library, one path, or the orphaned files.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $then = $this->thenRemove();
        $fits = match ($then) {
            ''                       => true,
            self::REMOVE_LIBRARY     => $this->libraryId() > 0,
            self::REMOVE_PATH, self::REMOVE_WORK_FOLDER => $this->path() !== '',
            default                  => false,
        };
        if (!$fits || ($then !== '' && $this->option('remove_key', SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_REMOVE_KEY) === '')) {
            return Result::invalidArgumentFailure('Purge Scanned Data cannot remove that after its purge.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        return null;
    }

    private function libraryId(): int
    {
        return Cast::toInt($this->taskRunOptions->get('purge_library_id', SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_LIBRARY_ID));
    }

    private function path(): string
    {
        return trim($this->option('purge_path', SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_PATH));
    }

    private function orphanedFiles(): bool
    {
        return Cast::toBool($this->taskRunOptions->get('purge_orphaned_files', SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_ORPHANED_FILES));
    }

    private function thenRemove(): string
    {
        return $this->option('then_remove', SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_THEN_REMOVE);
    }

    private function option(string $key, string $default): string
    {
        return Cast::toString($this->taskRunOptions->get($key, $default));
    }
}
