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
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\AlbumsWithoutMediaCleaner;
use App\Library\Cleanup\LibraryDataPurger;
use App\Library\Libraries\LibraryRemoval;
use App\Library\Libraries\LibraryRepository;
use App\Library\Services\WorkFolderService;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRunOptions;
use Override;

/**
 * Purge Scanned Data for one library, one library path, a work folder, the orphaned files, the
 * empty titles, or the albums without audio or video, which Settings → Libraries and Settings →
 * Database start once a person confirms the purge.
 *
 * The purge runs here rather than in the request, because a library's purge takes minutes and
 * {@see LibraryDataPurger} deletes it a batch at a time so its memory stays the size of a batch.
 * It conflicts with every task that writes the rows of a scan or a connection, so no scan of
 * the library runs while its purge does. A launch may ask to remove the library, the path, or
 * the work folder once the purge succeeds, because the purge finds a library's files through
 * the library's own paths, and a removal before it would leave them with nothing to resolve by.
 *
 * The empty titles and the albums without audio or video are purged in one transaction, with
 * the titles the person checked in the dialog passed in `purge_title_ids`, because the dialog
 * lists every title the purge may take and a person chooses among them. They run here so that no
 * purge runs inside a web request, and so the dialog and the Tasks page follow them as they
 * follow every other purge.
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

    /** What the Task Monitor calls each removal, so a run's settings read as words. */
    public const array REMOVE_CHOICES = [
        ['value' => self::REMOVE_LIBRARY, 'label' => 'The Library'],
        ['value' => self::REMOVE_PATH, 'label' => 'The Library Path'],
        ['value' => self::REMOVE_WORK_FOLDER, 'label' => 'The Work Folder'],
    ];

    /** Which chosen titles a launch purges, the empty titles or the albums without audio or video. */
    public const string PURGE_EMPTY_TITLES = 'empty-titles';
    public const string PURGE_ALBUMS_WITHOUT_MEDIA = 'albums-without-media';

    /** What the Task Monitor calls each kind of chosen titles. */
    public const array TITLE_CHOICES = [
        ['value' => self::PURGE_EMPTY_TITLES, 'label' => 'Empty Titles'],
        ['value' => self::PURGE_ALBUMS_WITHOUT_MEDIA, 'label' => 'Albums Without Audio or Video'],
    ];

    /** The share of the progress bar the files take, with the titles after them. */
    private const int FILES_PERCENT = 85;

    public function __construct(
        private readonly LibraryDataPurger $purger,
        private readonly LibraryRemoval $removal,
        private readonly WorkFolderService $workFolders,
        private readonly AlbumsWithoutMediaCleaner $albumsWithoutMedia,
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
            return Result::dryRunNoOp(NameMark::fromStars('*Purge Scanned Data* deletes nothing during a dry run.'));
        }
        if ($this->chosenTitles() !== '') {
            return $this->purgeChosenTitles($reporter);
        }

        $libraryId = $this->libraryId();
        $path = $this->path();
        $what = $this->scopeName($libraryId, $path);
        $reporter->emit('running', 5, 'Finding the scanned data of ' . $what . '.', null, 'info');
        $stopped = false;
        // Each batch's line is written inside the batch's transaction, so it commits with the
        // batch, because Cancel Task stops the worker without letting it write again and the
        // monitor keeps the last line written.
        $committing = static function (string $step, int $done, int $total) use ($reporter): void {
            $reporter->writeCommittedLine(self::batchPercent($step, $done, $total), self::batchLine($step, $done, $total));
        };
        $progress = static function (string $step, int $done, int $total) use ($reporter, &$stopped): bool {
            // The line after the commit says the same and reaches the open pages too.
            $reporter->writeNextLine();
            $reporter->emit('running', self::batchPercent($step, $done, $total), self::batchLine($step, $done, $total), null, 'info');
            $stopped = $reporter->isCancelRequested();

            return !$stopped;
        };
        $purged = match (true) {
            $libraryId > 0 => $this->purger->purgeByLibrary($libraryId, $progress, $committing),
            $path !== ''   => $this->purger->purgeByPath($path, $progress, $committing),
            default        => $this->purger->purgeOrphanedFiles($progress, $committing),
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

        // The files purged are the run's count, which the results bar shows.
        $outcome = new SystemTaskOutcome(trim($this->sentence($what, $counts, $stopped, ReaderMessage::of($purged)) . $removed), count: SystemTaskCount::all($counts['files_deleted'], 'file', 'files', 'purged'));

        return Result::successWithObject($outcome, $outcome->terminalMessage(), LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /** How far a purge is after `$done` of the `$total` files or titles of `$step`. */
    private static function batchPercent(string $step, int $done, int $total): int
    {
        return $step === 'files'
            ? max(1, intdiv($done * self::FILES_PERCENT, max(1, $total)))
            : self::FILES_PERCENT + intdiv($done * (99 - self::FILES_PERCENT), max(1, $total));
    }

    /** The line a purge writes after `$done` of the `$total` files or titles of `$step`. */
    private static function batchLine(string $step, int $done, int $total): string
    {
        return $step === 'files'
            ? sprintf('Removed %s of %s.', CountFormatter::format($done), CountFormatter::withNoun($total, 'file', 'files'))
            : sprintf('Removed %s of %s.', CountFormatter::format($done), CountFormatter::withNoun($total, 'title', 'titles'));
    }

    /**
     * Purges the empty titles or the albums without audio or video, with the titles the person
     * checked, in one transaction.
     *
     * @return Result<TaskOutcome|null>
     */
    private function purgeChosenTitles(TaskProgressReporter $reporter): Result
    {
        $albums = $this->chosenTitles() === self::PURGE_ALBUMS_WITHOUT_MEDIA;
        $titleIds = $this->titleIds();
        // The removal is one transaction, so this line stays until it ends. The albums are the
        // ones the person chose, so the line counts them. The empty titles are every one the
        // purge finds plus the held ones the person checked, which only the purge counts.
        $reporter->emit('running', 6, $albums
            ? 'Removing ' . CountFormatter::withNoun(count($titleIds), 'album without audio or video', 'albums without audio or video') . '.'
            : 'Removing the empty titles.', null, 'info');
        $purged = $albums ? $this->albumsWithoutMedia->remove($titleIds) : $this->purger->purgeTitlesEmptiedByMoves($titleIds);
        $purged->log($this->resultHandler, __METHOD__);
        if ($purged->isFailure()) {
            return $purged;
        }
        $this->statistics->markAllStale()->log($this->resultHandler, __METHOD__);
        $titles = Cast::toInt($purged->getValue()['titles_deleted']);
        // The titles removed are the run's count, which the results bar shows, so the line says
        // nothing more, unless the purge said why it removed none.
        $outcome = match (true) {
            $albums => new SystemTaskOutcome('', count: SystemTaskCount::all($titles, 'album', 'albums', 'removed')),
            $titles === 0 && ReaderMessage::of($purged) !== '' => new SystemTaskOutcome(ReaderMessage::of($purged)),
            default => new SystemTaskOutcome('', count: SystemTaskCount::all($titles, 'empty title', 'empty titles', 'removed')),
        };

        return Result::successWithObject($outcome, $outcome->terminalMessage(), LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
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
        // The files purged are the run's count, which the results bar shows, and the titles stay
        // here, because they count another thing.
        $titles = CountFormatter::withNoun($counts['titles_deleted'], 'title', 'titles');
        if ($stopped) {
            return 'The purge of ' . $what . ' stopped early' . ($counts['titles_deleted'] > 0 ? ', after it removed ' . $titles : '') . '. Purge it again to remove the rest.';
        }
        if ($counts['files_deleted'] === 0 && $counts['titles_deleted'] === 0) {
            return $nothingReason !== '' ? rtrim($nothingReason, '.') . '.' : 'There was no scanned data of ' . $what . ' to purge.';
        }

        return 'The scanned data of ' . $what . ' is gone, along with ' . $titles . '.';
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
        $chosen = $this->chosenTitles();
        $scopes = ($this->libraryId() > 0 ? 1 : 0) + ($this->path() !== '' ? 1 : 0) + ($this->orphanedFiles() ? 1 : 0) + ($chosen !== '' ? 1 : 0);
        if ($scopes !== 1) {
            return Result::invalidArgumentFailure(NameMark::fromStars('*Purge Scanned Data* needs one library, one path, the orphaned files, the empty titles, or the albums without audio or video.'), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        if ($chosen !== '' && !in_array($chosen, [self::PURGE_EMPTY_TITLES, self::PURGE_ALBUMS_WITHOUT_MEDIA], true)) {
            return Result::invalidArgumentFailure(NameMark::fromStars('*Purge Scanned Data* purges only the empty titles or the albums without audio or video.'), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        if ($chosen === self::PURGE_ALBUMS_WITHOUT_MEDIA && $this->titleIds() === []) {
            return Result::invalidArgumentFailure('Choose an album to remove.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $then = $this->thenRemove();
        $fits = match ($then) {
            ''                       => true,
            self::REMOVE_LIBRARY     => $this->libraryId() > 0,
            self::REMOVE_PATH, self::REMOVE_WORK_FOLDER => $this->path() !== '' && $chosen === '',
            default                  => false,
        };
        if (!$fits || ($then !== '' && $this->option('remove_key', SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_REMOVE_KEY) === '')) {
            return Result::invalidArgumentFailure(NameMark::fromStars('*Purge Scanned Data* cannot remove that after its purge.'), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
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

    /** Which chosen titles the launch purges, or empty for a library, a path, or the orphaned files. */
    private function chosenTitles(): string
    {
        return trim($this->option('purge_titles', SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_TITLES));
    }

    /**
     * The titles the person checked, which the launch names as IDs separated by commas.
     *
     * @return list<int>
     */
    private function titleIds(): array
    {
        $ids = array_map(static fn(string $id): int => Cast::toInt(trim($id)), explode(',', $this->option('purge_title_ids', SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_TITLE_IDS)));

        return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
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
