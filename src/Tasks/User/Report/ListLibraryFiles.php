<?php

declare(strict_types=1);

namespace App\Tasks\User\Report;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\History\FileRemoval;
use App\Library\History\FileRemovalWording;
use App\Library\History\HistoryDay;
use App\Library\History\HistoryFile;
use App\Library\History\HistoryScope;
use App\Library\History\LibraryHistoryRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\SettlesLibraryFilesInterface;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SettledFile;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Manage\AddToMediaManager;

/**
 * Lists the library's files from its history: what it holds now, what it has lost, or what
 * it held on a date, each file marked Current or Removed.
 *
 * The run opens no file. It reads the history, provides each file's path in path order and
 * settles every path as the library file the history names, so a removed file keeps its row.
 * A path two removed files share is listed once, as the newer of them.
 */
#[Task(
    resultProfile: TaskResultProfile::Finder,
    resultWords  : ['match' => 'Removed', 'not_match' => 'Current'],
    processedVerb: 'listed',
    key          : 'f40cb90c',
    label        : 'List Library File History',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists the files the library holds, the files it has lost, or the files it held on a date, with when and why each removed file went. Reads the library\'s history and opens no file.',
    icon         : 'fa-clock-rotate-left',
    category     : 'find',
    defaults     : [
        self::OPTION_LISTING => self::FILES_BOTH,
        self::OPTION_DATE  => '',
        self::OPTION_REMOVED_LIBRARIES => false,
    ],
    optionsSchema: [
        [
            'key'         => self::OPTION_LISTING,
            'type'        => 'select',
            'label'       => 'Files to List',
            'description' => 'Which files the list holds. ' . NameMark::OPEN . 'Current and Removed' . NameMark::CLOSE . ' marks each file Current or ' . NameMark::OPEN . 'Removed' . NameMark::CLOSE . '.',
            'options'     => [
                ['value' => self::FILES_CURRENT, 'label' => 'Current Files'],
                ['value' => self::FILES_REMOVED, 'label' => 'Removed Files'],
                ['value' => self::FILES_BOTH, 'label' => 'Current and Removed'],
            ],
        ],
        [
            'key'         => self::OPTION_DATE,
            'type'        => 'date',
            'label'       => 'As-of Date',
            'description' => 'Removed Files lists the files removed after this day, and blank lists every removal Tabularr knows. Current and Removed lists the library as it was at the end of this day, and blank lists every current file and every removal. Current Files ignores it.',
        ],
        [
            'key'         => self::OPTION_REMOVED_LIBRARIES,
            'type'        => 'checkbox',
            'label'       => 'Include Removed Libraries',
            'description' => 'Adds the files of every library removed from Tabularr, and of every folder removed from a library, which cannot be chosen as a folder in the Run Task panel. When Files to List is Current Files, it adds nothing, because the files of a removed library or folder are no longer current.',
        ],
    ],
    resultColumns: [
        ['key' => self::RESULT_REMOVED, 'label' => 'Removed', 'type' => 'text', 'scope' => 'file'],
        ['key' => self::RESULT_WHY, 'label' => 'Why', 'type' => 'text', 'scope' => 'file'],
    ],
    resultLayout : [
        ['result' => self::RESULT_REMOVED],
        ['result' => self::RESULT_WHY],
        ['column' => 'title.tmdb_id'],
        ['column' => 'title.tvdb_id'],
        ['column' => 'title.imdb_id'],
        ['column' => 'title.musicbrainz_release_group_id'],
    ],
    mutatesFiles : false,
    sharedOptions: false,
    resultListsRemovedFiles: true,
    resultTasks  : [AddToMediaManager::class],
)]
class ListLibraryFiles extends AbstractBatchProcessor implements SettlesLibraryFilesInterface
{
    public const string OPTION_LISTING = 'listing';
    public const string OPTION_DATE = 'date';
    public const string OPTION_REMOVED_LIBRARIES = 'removed_libraries';

    public const string FILES_CURRENT = 'current';
    public const string FILES_REMOVED = 'removed';
    public const string FILES_BOTH = 'both';

    public const string RESULT_REMOVED = 'removed';
    public const string RESULT_WHY = 'why';

    /** @var array<int, string> Every listed path, in path order, keyed from 0. */
    private array $paths = [];

    /** @var array<int, int> The media_files id each path is listed under, by position. */
    private array $ids = [];

    /** @var array<int, array{removed: string, why: string}> A removed file's values, by its media_files id. */
    private array $removals = [];

    /** The position the run asked about last, where the next question usually lands. */
    private int $cursor = 0;

    public function __construct(
        Config                                     $config,
        LoggerInterface                            $logger,
        ResultHandler                              $resultHandler,
        private readonly LibraryHistoryRepository  $history,
        private readonly TaskRunOptions            $taskRunOptions,
        private readonly TaskRegistry              $taskRegistry,
        private readonly DateFormatterFactory      $dateFormatterFactory,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function provideFiles(BatchProgressListener $listener, ?FileMutationClaim $claim): array
    {
        $this->paths = [];
        $this->ids = [];
        $this->removals = [];
        $this->cursor = 0;

        $files = $this->filesOption();
        $endOfDay = $this->endOfDateOption();
        $scope = $this->scope();
        $timezone = $this->dateFormatterFactory->create()->timezone();

        // Two flat lists rather than a row per file: a whole library is about 138,000 files.
        $collect = function (HistoryFile $file) use ($timezone): bool {
            $this->paths[] = $file->path;
            $this->ids[] = $file->listedFileId();
            if ($file->removal !== null) {
                $this->removals[$file->mediaFileId] = $this->removalValues($file, $file->removal, $timezone);
            }

            return true;
        };

        $reads = match (true) {
            $files === self::FILES_CURRENT => [fn(): Result => $this->history->streamFilesAt(time(), $scope, false, $collect)],
            $files === self::FILES_REMOVED => [fn(): Result => $this->history->streamRemovedAfter($endOfDay, $scope, $collect)],
            $endOfDay !== null             => [fn(): Result => $this->history->streamFilesAt($endOfDay, $scope, false, $collect)],
            default                        => [
                fn(): Result => $this->history->streamFilesAt(time(), $scope, false, $collect),
                fn(): Result => $this->history->streamRemovedAfter(null, $scope, $collect),
            ],
        };
        foreach ($reads as $read) {
            if ($read()->isFailure()) {
                $this->logger->error('The library history could not be read, so the list is empty.', LogCategory::forClass(self::class));
                $this->paths = [];
                $this->ids = [];
                $this->removals = [];
                return [];
            }
        }

        $this->keepInPathOrder();
        $this->logger->info(sprintf(
            'Listed %s from the library history, %s of them removed.',
            CountFormatter::withNoun(count($this->paths), 'file', 'files'),
            CountFormatter::format(count($this->removals)),
        ), LogCategory::forClass(self::class));

        // The lists are packed from 0, so this shares the array rather than copying it.
        return array_values($this->paths);
    }

    /** Every provided path is settled, a removed one as matched with its report. */
    #[\Override]
    public function settledOutcome(string $path): ?ProcessOutcome
    {
        $index = $this->indexOf($path);
        if ($index === null) {
            return null;
        }
        $removal = $this->removals[$this->ids[$index]] ?? null;
        if ($removal === null) {
            return new ProcessOutcome(ItemResolution::Evaluated, writeRunHistory: false);
        }

        return (new ProcessOutcome(ItemResolution::Evaluated, matched: true, writeRunHistory: false))
            ->withReport(FileReport::summary('Removed ' . $removal[self::RESULT_REMOVED] . '. ' . $removal[self::RESULT_WHY] . '.'));
    }

    #[\Override]
    public function settledFile(string $path): ?SettledFile
    {
        $index = $this->indexOf($path);
        if ($index === null) {
            return null;
        }

        return new SettledFile($this->ids[$index], $this->removals[$this->ids[$index]] ?? []);
    }

    /**
     * Every path the run processes was settled, so a path reaching here is one the history did
     * not list.
     *
     * @return Result<ProcessOutcome|null>
     */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return Result::invalidArgumentFailure('The library history does not list this file.', LogLevel::Warning)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** The history the run lists, with every removed library's files when the option asks. */
    private function scope(): HistoryScope
    {
        return HistoryScope::forTargets(
            $this->runOptions->isRunAll(),
            array_values($this->runOptions->getDirectories()),
            array_values($this->runOptions->getFiles()),
            Cast::toBool($this->taskRunOptions->get(self::OPTION_REMOVED_LIBRARIES, false)),
        );
    }

    /** The List option, Removed Files when the value is none of the three. */
    private function filesOption(): string
    {
        $files = Cast::toString($this->taskRunOptions->get(self::OPTION_LISTING, self::FILES_REMOVED));

        return in_array($files, [self::FILES_CURRENT, self::FILES_REMOVED, self::FILES_BOTH], true) ? $files : self::FILES_REMOVED;
    }

    /** The last second of the Date option's day in the app's time zone, or null for a blank or malformed date. */
    private function endOfDateOption(): ?int
    {
        $date = trim(Cast::toString($this->taskRunOptions->get(self::OPTION_DATE, '')));
        if ($date === '') {
            return null;
        }
        return HistoryDay::endOf($date, $this->dateFormatterFactory->create()->timezone());
    }

    /** @return array{removed: string, why: string} */
    private function removalValues(HistoryFile $file, FileRemoval $removal, \DateTimeZone $timezone): array
    {
        $removedAt = DbClock::parse($removal->removedAt);
        $when = $removedAt === null ? $removal->removedAt : (new \DateTimeImmutable('@' . $removedAt))->setTimezone($timezone)->format('Y-m-d H:i');

        return [self::RESULT_REMOVED => $when, self::RESULT_WHY => $this->why($file, $removal)];
    }

    /** Why a file left, in the words the exported library list uses too. */
    private function why(HistoryFile $file, FileRemoval $removal): string
    {
        return FileRemovalWording::whyOf($file, $removal->taskKey === null ? '' : $this->taskRegistry->labelFor($removal->taskKey));
    }

    /**
     * Sorts the lists by path and keeps one entry per path, the one with the highest id. A
     * single history read arrives sorted, so the sort runs only after two reads or nested
     * folders.
     */
    private function keepInPathOrder(): void
    {
        $count = count($this->paths);
        for ($i = 1; $i < $count; $i++) {
            if ((strcmp($this->paths[$i - 1], $this->paths[$i]) ?: $this->ids[$i - 1] <=> $this->ids[$i]) > 0) {
                array_multisort($this->paths, SORT_STRING, $this->ids, SORT_NUMERIC);
                break;
            }
        }

        $kept = 0;
        for ($i = 0; $i < $count; $i++) {
            if ($kept > 0 && $this->paths[$kept - 1] === $this->paths[$i]) {
                unset($this->removals[$this->ids[$kept - 1]]);
                $this->ids[$kept - 1] = $this->ids[$i];
                continue;
            }
            $this->paths[$kept] = $this->paths[$i];
            $this->ids[$kept] = $this->ids[$i];
            $kept++;
        }
        if ($kept < $count) {
            $this->paths = array_slice($this->paths, 0, $kept);
            $this->ids = array_slice($this->ids, 0, $kept);
        }
    }

    /**
     * A path's position. The run asks in the order provided, so the last position or the one
     * after it answers almost every question, and a binary search answers the rest.
     */
    private function indexOf(string $path): ?int
    {
        foreach ([$this->cursor, $this->cursor + 1] as $guess) {
            if (($this->paths[$guess] ?? null) === $path) {
                $this->cursor = $guess;
                return $guess;
            }
        }
        $low = 0;
        $high = count($this->paths) - 1;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            $order = strcmp($this->paths[$middle], $path);
            if ($order === 0) {
                $this->cursor = $middle;
                return $middle;
            }
            if ($order < 0) {
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }

        return null;
    }
}
