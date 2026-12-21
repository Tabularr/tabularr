<?php

declare(strict_types=1);

namespace App\Tasks\User\Metadata;

use App\Config\Config;
use App\Connections\Registry\ConnectionChange;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\PlexmatchWarnings;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Plexmatch\PlexmatchDisk;
use App\MediaServer\Plexmatch\PlexmatchNoLine;
use App\MediaServer\Plexmatch\PlexmatchRefusal;
use App\MediaServer\Plexmatch\PlexmatchResult;
use App\MediaServer\Plexmatch\PlexmatchResultKind;
use App\MediaServer\Plexmatch\PlexmatchRun;
use App\MediaServer\Plexmatch\PlexmatchRunFactory;
use App\MediaServer\Plexmatch\PlexmatchRunOptions;
use App\MediaServer\Plexmatch\PlexmatchText;
use App\Tasks\Batch\Contracts\NarrowsFoundFilesInterface;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\NarrowsInBuffers;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Execution\TaskRunOptions;

/**
 * What the two `.plexmatch` tasks share: one request for each series, its options, and its reasons.
 * The tasks report by title, so each series is one row that opens to list its files, and each file
 * carries the outcome of its series' request.
 *
 * The run is made once its files are known, because one save of the watch history holds every
 * series of it.
 */
abstract class AbstractPlexmatchTask extends AbstractBatchProcessor implements NarrowsFoundFilesInterface
{
    use NarrowsInBuffers;

    public const string OPTION_SAVE = 'save_watch_history';
    public const string OPTION_REFRESH = 'refresh_in_plex';

    public const bool DEFAULT_SAVE = true;
    public const bool DEFAULT_REFRESH = true;

    /** What both tasks may lose, over their options. */
    protected const array NOTICE = [
        'message' => 'Episodes that move to another season or number in Plex lose the posters and locks set on them by hand.',
        'type'    => 'warning',
    ];

    #[SkipReason(when: 'The file belongs to no series of the library, or lies outside its title folder.')]
    private const string NOT_SERIES = 'The file belongs to no series';

    #[SkipReason(when: 'No enabled Plex connection holds the series, as of its last sync.', blocked: true)]
    private const string NOT_IN_PLEX = 'No Plex library holds the series';

    #[SkipReason(when: 'A Plex library that holds the series uses an agent that reads NFO files. Plex does not read the NFO file of a video a line names.', blocked: true)]
    private const string READS_NFO = 'Its Plex library reads NFO files, which a .plexmatch turns off';

    #[SkipReason(when: 'Every file stands at its own number in the order Plex shows the series in, so no file needs a line.')]
    private const string EVERY_FILE_AT_ITS_NUMBER = 'No .plexmatch file was written. Every file is at its own episode number in {order}, the order Plex uses';

    #[SkipReason(when: 'Every file stands at its own number in the order Plex shows the series in, and Plex shows none of them wrong, but no match proves the episode of some files, so Tabularr cannot tell whether Plex shows them right, as the In Plex cell of the series\' card under Episode Matching says Not known.', blocked: true)]
    private const string FILES_NOT_KNOWN = 'No .plexmatch file was written. Tabularr cannot tell whether Plex shows every file as the right episode in {order}, the order Plex uses, because no match proves the episode of some files, or Plex does not show them by the episode a proving match names';

    #[SkipReason(when: 'Plex shows the series in an order that is not TMDB\'s, and a line holds TMDB\'s numbers. Set The Movie Database, or one of its groups, on the series in Plex first.', blocked: true)]
    private const string NOT_TMDB_ORDER = 'Plex shows the series in {order}, which is not an order of TMDB\'s';

    #[SkipReason(when: 'Two Plex libraries that hold the series show it in different orders, and one file cannot say both numbers.', blocked: true)]
    private const string ORDERS_DIFFER = 'Its Plex libraries show it in different orders';

    #[SkipReason(when: 'The files are not counted in every order Plex lists, because TMDB\'s orders were not fetched since.', blocked: true)]
    private const string ORDERS_UNREAD = 'The files are not compared with every order Plex lists';

    #[SkipReason(when: 'No file has a sure episode at another number, so a file would hold no line. The details say why.')]
    private const string NO_LINES = 'No file gets a line';

    #[SkipReason(when: 'Each file that needs a line would take the episode number of another file, which keeps that number because its file name has it, because Plex already shows it right, or because it gets no line itself. Plex takes two files at one number for two versions of one episode.')]
    private const string NO_LINES_TAKEN = 'No .plexmatch file was written, because each line would give a file an episode number that another file already has';

    #[SkipReason(when: 'Tabularr is not sure which episode each file holds that is not right by its file name. Compare, on the *Order* tab of the series, is where you say which it is.')]
    private const string NO_LINES_UNSURE = 'No .plexmatch file was written. Each file that is not right by its file name has no sure episode in {order}';

    #[SkipReason(when: 'Each file that would need a line holds several episodes, and a line names only one.')]
    private const string NO_LINES_DOUBLES = 'No .plexmatch file was written. Each file that would need a line holds several episodes, and a line names only one';

    #[SkipReason(when: 'Plex\'s own list of the order it shows the series in has the episode of each file Plex shows wrong at no number or at more than one, so a line could not say which.')]
    private const string NO_LINES_NOT_LISTED = 'No .plexmatch file was written. Plex\'s list of {order} has the episode of each file it shows wrong at no number or at more than one';

    #[SkipReason(when: 'Every file has its episode number in its file name already.')]
    private const string NO_LINES_ALL_RIGHT = 'No .plexmatch file was written. Every file is right by its file name';

    #[SkipReason(when: 'The file holds something other than what Tabularr wrote, such as a line added by hand or by Sonarr, and stays as it is.', blocked: true)]
    private const string SOMEONE_ELSES = 'Its .plexmatch was written by someone else';

    #[SkipReason(when: '*Keep Watch History* is on, and the Plex connection does not permit writing watch history, so nothing could be put back.', blocked: true)]
    private const string WATCH_HISTORY_NOT_ALLOWED = "Allow Writing Watch History is off in Tabularr's {server} connection";

    #[SkipReason(when: '*Set Episode Order in Media Servers*, *Rename Files to Episode Order*, or the other .plexmatch task works on the series, or its watch history is being put back. Which one follows the reason.', blocked: true)]
    private const string BUSY = 'Another task is working on the series';

    #[SkipReason(when: 'The file Tabularr wrote holds these lines already.')]
    private const string CURRENT = 'Its .plexmatch holds these lines already';

    #[SkipReason(when: 'Tabularr wrote no .plexmatch for the series.')]
    private const string NONE_WRITTEN = 'Tabularr wrote no .plexmatch here';

    #[SkipReason(when: 'An earlier run emptied the file, and only a run with *Scan Series in Plex* on sees Plex read it and then deletes it. Plex keeps what a file deleted before that said.')]
    private const string WAITS_FOR_A_REFRESH = 'Its .plexmatch is empty and waits for a run that has Plex scan the series';

    private ?PlexmatchRun $run = null;

    /** @var list<string> the title folders of this run */
    private array $titlePaths = [];

    /** @var array<string, list<string>> the files a run names, by title folder, such as those a media manager just imported */
    protected array $namedFiles = [];

    /** @var array<string, true> the title folders the buffers narrowed so far held, in their order */
    private array $runTitles = [];

    /** @var list<string>|null what the media managers do to the files, read once in a run */
    private ?array $warnings = null;

    /** @var array<string, Result<ProcessOutcome>> what the request for each series did, by title folder */
    private array $settled = [];

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly TitlePathResolver $titlePathResolver,
        private readonly PlexmatchRunFactory $runs,
        private readonly PlexmatchWarnings $plexmatchWarnings,
        private readonly TaskRunOptions $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** What this task does to one series. */
    abstract protected function processSeries(PlexmatchRun $run, string $titlePath, TaskRunFile $taskRunFile): PlexmatchResult;

    /** Why its save of watch history was made, as the list of saves says it. */
    abstract protected function saveReason(): string;

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    /**
     * Every file the run found, and the paths the run takes beside them. The run learns its series
     * here, before its first file, because one save of the watch history holds every series of it.
     */
    #[\Override]
    public function beginNarrowing(): void
    {
        $this->run = null;
        $this->warnings = null;
        $this->settled = [];
        $this->runTitles = [];
        $this->titlePaths = [];
        $this->namedFiles = [];
    }

    #[\Override]
    public function narrowBuffer(array $files): array
    {
        $named = $this->runOptions->getFiles() !== [];
        foreach ($files as $file) {
            $titlePath = $this->titlePathResolver->getTitlePath($file);
            if ($titlePath === '' || $titlePath === $file) {
                continue;
            }
            if ($named) {
                $this->namedFiles[$titlePath][] = $file;
            }
            $this->runTitles[$titlePath] = true;
        }

        return $files;
    }

    #[\Override]
    public function filesAfterNarrowing(): array
    {
        $this->titlePaths = array_map(strval(...), array_keys($this->runTitles));
        $this->runTitles = [];

        return $this->filesBeyond($this->titlePaths);
    }

    /**
     * Paths the run takes beside one video of each series.
     *
     * @param list<string> $titlePaths The title folders of the run.
     * @return list<string>
     */
    protected function filesBeyond(array $titlePaths): array
    {
        return [];
    }

    /**
     * The first file of a series makes the series' one request, and every file of the series carries
     * its outcome. Each file keeps the written `.plexmatch` file in its own history, because the file
     * matches its series, and the folder's history shows the run's changes to its files as one.
     */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $titlePath = $this->titlePathResolver->getTitlePath($taskRunFile->getRealPath());
        if ($titlePath === '') {
            return ItemResult::skipped(TaskSkip::of(self::NOT_SERIES));
        }
        if (isset($this->settled[$titlePath])) {
            return $this->settled[$titlePath];
        }
        $run = $this->run();
        if ($run->isFailure()) {
            return $this->settled[$titlePath] = self::unfinished($run);
        }
        $result = $this->processSeries($run->getValue(), $titlePath, $taskRunFile);

        $settled = match ($result->kind) {
            PlexmatchResultKind::Failed  => self::unfinished($result->failure ?? Result::runtimeFailure('The run ended early')),
            PlexmatchResultKind::Held    => $result->failure ?? self::unfinished(Result::runtimeFailure('The run ended early')),
            PlexmatchResultKind::Refused => $this->refused($result),
            PlexmatchResultKind::Would   => Result::successWithObject(new ProcessOutcomeBuilder()->markWouldChange()->report($this->report($result))->build()),
            PlexmatchResultKind::Done    => Result::successWithObject(new ProcessOutcomeBuilder()->recordMetadataChange(MetadataChangeFact::sidecarWritten(PlexmatchText::FILE_NAME, PlexmatchDisk::path($titlePath)))->report($this->report($result))->build()),
        };
        $outcome = $settled->isSuccess() ? $settled->getValue() : null;
        if ($outcome instanceof ProcessOutcome && $outcome->report !== null) {
            $this->reportUnit($taskRunFile, $outcome->report);
        }

        return $this->settled[$titlePath] = $settled;
    }

    /**
     * The series' other files in the batch at work, which carry the outcome of the series' one change,
     * so a task that claims the first file holds them with it. A batch holds one series' files unless
     * the command line names another batch mode.
     *
     * @return list<string>
     */
    protected function seriesFilesAlong(string $titlePath, TaskRunFile $taskRunFile): array
    {
        $along = [];
        foreach ($this->batchInWork()?->getTaskRunFiles() ?? [] as $file) {
            $path = $file->getRealPath();
            if ($path !== $taskRunFile->getRealPath() && $this->titlePathResolver->getTitlePath($path) === $titlePath) {
                $along[] = $path;
            }
        }

        return $along;
    }

    /**
     * @param Result<mixed> $cause
     * @return Result<ProcessOutcome>
     */
    private static function unfinished(Result $cause): Result
    {
        return Result::commandFailure('The .plexmatch could not be finished')->withCause($cause)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<PlexmatchRun> */
    private function run(): Result
    {
        if ($this->run === null) {
            $created = $this->runs->create(new PlexmatchRunOptions(
                Cast::toBool($this->taskRunOptions->get(self::OPTION_SAVE, self::DEFAULT_SAVE)),
                Cast::toBool($this->taskRunOptions->get(self::OPTION_REFRESH, self::DEFAULT_REFRESH)),
                $this->runOptions->isDryRun(),
                $this->saveReason(),
                $this->titlePaths,
            ))->log($this->resultHandler, __METHOD__);
            if ($created->isFailure()) {
                return Result::databaseFailure("The series of the run could not be read
" . $created->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            $this->run = $created->getValue();
        }

        return Result::successWithObject($this->run);
    }

    /** @return Result<ProcessOutcome> */
    private function refused(PlexmatchResult $result): Result
    {
        $skip = match ($result->refusal) {
            PlexmatchRefusal::NotSeries, null        => TaskSkip::of(self::NOT_SERIES),
            PlexmatchRefusal::NotInPlex              => TaskSkip::of(self::NOT_IN_PLEX),
            PlexmatchRefusal::ReadsNfo               => TaskSkip::of(self::READS_NFO),
            PlexmatchRefusal::OrderFits              => TaskSkip::of(self::EVERY_FILE_AT_ITS_NUMBER, order: $result->orderName),
            PlexmatchRefusal::NotKnown               => TaskSkip::of(self::FILES_NOT_KNOWN, order: $result->orderName)->withDetail(FileReportDetail::text(NameMark::fromStars('Choose the episode of each such file in *Choose Episodes*, which the *Choose Episodes* button on the series\' card under Episode Matching opens.'))),
            PlexmatchRefusal::NotTmdbOrder           => TaskSkip::of(self::NOT_TMDB_ORDER, order: $result->orderName !== '' ? $result->orderName : 'no order'),
            PlexmatchRefusal::OrdersDiffer           => TaskSkip::of(self::ORDERS_DIFFER),
            PlexmatchRefusal::OrdersUnread           => TaskSkip::of(self::ORDERS_UNREAD)->withDetail(FileReportDetail::text(NameMark::fromStars('Run *Get Latest from TMDB*, or choose *Fetch Other Orders* on the card of the series under Episode Matching.'))),
            PlexmatchRefusal::NoLines                => $result->noLine === null ? TaskSkip::of(self::NO_LINES) : self::noLineSkip($result->noLine, $result->orderName),
            PlexmatchRefusal::SomeoneElses           => TaskSkip::of(self::SOMEONE_ELSES),
            PlexmatchRefusal::WatchHistoryNotAllowed => TaskSkip::of(self::WATCH_HISTORY_NOT_ALLOWED, server: $result->orderName)->withDetail(FileReportDetail::text(sprintf(NameMark::fromStars('Open %s on the %s page of *Settings* and turn on %s under Plex Permissions, or turn *Keep Watch History* off.'), $result->orderName, SettingsPath::Connections->page(), ConnectionChange::WatchHistory->label()))),
            PlexmatchRefusal::Busy                   => TaskSkip::of(self::BUSY),
            PlexmatchRefusal::Current                => TaskSkip::of(self::CURRENT),
            PlexmatchRefusal::NoneWritten            => TaskSkip::of(self::NONE_WRITTEN),
            PlexmatchRefusal::WaitsForARefresh       => TaskSkip::of(self::WAITS_FOR_A_REFRESH),
        };
        foreach ($result->details as $detail) {
            $skip = $skip->withDetail(FileReportDetail::text($detail));
        }

        return $result->refusal?->isDone() === true ? ItemResult::unchanged($skip) : ItemResult::skipped($skip);
    }

    /**
     * The reason of a series no file of which gets a line, naming the cause the plan found, which the
     * series' row says and the card of the series gives as the reason its button is off.
     */
    public static function noLineSkip(PlexmatchNoLine $cause, string $orderName): TaskSkip
    {
        $order = $orderName !== '' ? $orderName : 'the order Plex uses';

        return match ($cause) {
            PlexmatchNoLine::Taken           => TaskSkip::of(self::NO_LINES_TAKEN),
            PlexmatchNoLine::TakenShownRight => TaskSkip::of(self::NO_LINES_TAKEN),
            PlexmatchNoLine::Unsure          => TaskSkip::of(self::NO_LINES_UNSURE, order: $order),
            PlexmatchNoLine::Doubles         => TaskSkip::of(self::NO_LINES_DOUBLES),
            PlexmatchNoLine::NotListed       => TaskSkip::of(self::NO_LINES_NOT_LISTED, order: $order),
            PlexmatchNoLine::AllRight        => TaskSkip::of(self::NO_LINES_ALL_RIGHT),
        };
    }

    private function report(PlexmatchResult $result): FileReport
    {
        $report = FileReport::summary($result->summary);
        foreach ([...$result->details, ...$this->warnings()] as $detail) {
            $report = $report->withDetail(FileReportDetail::text($detail));
        }

        return $result->file === '' ? $report : $report->withDetail(FileReportDetail::output($result->file));
    }

    /** @return list<string> */
    private function warnings(): array
    {
        return $this->warnings ??= $this->plexmatchWarnings->all();
    }
}
