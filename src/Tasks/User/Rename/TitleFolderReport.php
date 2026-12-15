<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFolderRenamers;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use App\MediaManager\TitleFolders\TitleFolderComparer;
use App\MediaManager\TitleFolders\TitleFolderComparison;
use App\MediaManager\TitleFolders\TitleFolderDifference;
use App\MediaManager\TitleFolders\WrongTitleHeldNotice;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;

/**
 * Lists how each series and movie folder's name differs from the name Sonarr or Radarr
 * suggests, and changes nothing.
 *
 * The suggestion is read as Rename Title Folders to Match Media Manager reads it, without sending the media manager
 * anything. It reports by title, so each title is one row that opens to list its files, and every
 * file of the title carries the title's verdict and values, which the results view lists for each.
 */
#[ReadsConnections(through: [ConnectionRunWatch::class], one: 'its titles were not read', many: 'their titles were not read')]
#[Task(
    resultProfile: TaskResultProfile::Finder,
    resultWords  : ['match' => 'Differs', 'not_match' => 'Matches', 'noun' => 'differing folder', 'nouns' => 'differing folders'],
    key          : 'cdcdeb71',
    label        : 'Find Renamed Title Folders',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists series and movie folders whose names differ from the names Sonarr or Radarr suggest, or whose title neither holds, and renames nothing.',
    icon         : 'fa-code-compare',
    category     : 'find',
    defaults     : [
        'check_file_use' => false,
        'skip_processed' => false,
        'write_log_file'        => false,
        'include_extensions'   => ['@video'],
        'include_kept'   => false,
    ],
    optionsSchema: [
        [
            'key'         => 'include_kept',
            'type'        => 'checkbox',
            'label'       => 'Include Kept Folder Names',
            'description' => 'Folders whose names are kept on purpose are listed with every difference. When the option is off, a kept folder is listed only when its ID is wrong or the media manager holds another ID for it.',
        ],
    ],
    resultColumns: [
        ['key' => self::RESULT_DIFFERENCES, 'label' => 'Differences', 'type' => 'text', 'scope' => 'file'],
        ['key' => self::RESULT_PRIORITY, 'label' => 'Priority', 'type' => 'integer', 'scope' => 'file'],
        ['key' => self::RESULT_FOLDER, 'label' => 'Folder', 'type' => 'text', 'scope' => 'file'],
        ['key' => self::RESULT_SUGGESTED, 'label' => 'Suggested Folder', 'type' => 'text', 'scope' => 'file'],
        ['key' => self::RESULT_FOLDER_ID, 'label' => 'Folder ID', 'type' => 'text', 'scope' => 'file'],
        ['key' => self::RESULT_MANAGER_ID, 'label' => 'Media Manager ID', 'type' => 'text', 'scope' => 'file'],
        ['key' => self::RESULT_KEPT, 'label' => 'Kept', 'type' => 'text', 'scope' => 'file'],
    ],
    resultLayout : [
        ['result' => self::RESULT_PRIORITY, 'sort' => 'asc'],
        ['result' => self::RESULT_DIFFERENCES],
        ['result' => self::RESULT_FOLDER],
        ['result' => self::RESULT_SUGGESTED],
        ['result' => self::RESULT_FOLDER_ID],
        ['result' => self::RESULT_MANAGER_ID],
        ['result' => self::RESULT_KEPT],
    ],
    mutatesFiles : false,
    resultTasks  : [SyncTitleFolderName::class],
    notice       : [
        'message' => 'Reads each folder\'s suggested name from Sonarr or Radarr and renames nothing. A run over a whole library asks Sonarr or Radarr once for each series or movie.',
        'type'    => 'info',
    ],
    requiredConnections: [ConnectionRole::MediaManager],
    connectionKinds: [MediaKind::Series, MediaKind::Movie],
    reportUnit: ReportUnit::Title,
)]
class TitleFolderReport extends AbstractBatchProcessor
{
    public const string RESULT_DIFFERENCES = 'differences';
    public const string RESULT_PRIORITY = 'priority';
    public const string RESULT_FOLDER = 'folder';
    public const string RESULT_SUGGESTED = 'suggested_folder';
    public const string RESULT_FOLDER_ID = 'folder_id';
    public const string RESULT_MANAGER_ID = 'manager_id';
    public const string RESULT_KEPT = 'kept';

    /** The Kept column's value for a folder whose name is kept on purpose. */
    public const string KEPT_VALUE = 'Kept';

    /** The Kept column's value for a folder whose name Shorten Long Paths for Windows gave it, which is kept on purpose for that reason. */
    public const string SHORTENED_VALUE = 'Kept, Shortened for Windows';

    /** The Kept column's value for a folder whose name Replace Special Characters gave it, kept on purpose for that reason. */
    public const string CHARACTERS_VALUE = 'Kept, Special Characters Replaced';

    /** The Kept column's value for a folder whose name Shorten Long Titles gave it, kept on purpose for that reason. */
    public const string TITLE_LENGTH_VALUE = 'Kept, Long Title Shortened';

    /** The Kept column's value for a folder whose name both options gave it, kept on purpose for that reason. */
    public const string CHARACTERS_AND_LENGTH_VALUE = 'Kept, Special Characters Replaced and Long Title Shortened';

    #[SkipReason(when: 'The file sits directly in a library root, or outside every library, so it has no title folder to compare.', blocked: true)]
    private const string NO_TITLE_FOLDER = 'The file is not inside a title folder';

    #[SkipReason(when: 'The title is music or another kind that no Sonarr or Radarr folder format names.')]
    private const string NOT_SERIES_OR_MOVIE = 'This report covers series and movies';

    #[SkipReason(when: 'The title is a copy in another root folder, and the media manager holds its series or movie at the other folder.', blocked: true)]
    private const string HELD_ELSEWHERE = '{manager} holds this title at another folder';

    #[SkipReason(when: 'The media manager gives no folder name for this kind of title.')]
    private const string NO_FOLDER_FORMAT = '{manager} does not rename this kind of title';

    #[SkipReason(when: 'The title folder already has the name the media manager suggests.')]
    private const string MATCHES = 'The folder matches {manager}';

    #[SkipReason(when: 'The folder\'s name is kept on purpose, its ID is unchanged, and *Include Kept Folder Names* is off.')]
    private const string KEPT = 'The folder name is kept on purpose';

    #[SkipReason(when: 'The folder still has the shorter name *Shorten Long Paths for Windows* gave it so that its files fit a Windows path, its ID is unchanged, and *Include Kept Folder Names* is off.')]
    private const string SHORTENED = 'Shorten Long Paths for Windows shortened the folder name, which is kept on purpose';

    #[SkipReason(when: 'The folder still has the folder name that *Replace Special Characters* or *Shorten Long Titles* of a task that renames title folders gave it, its ID is unchanged, and *Include Kept Folder Names* is off.')]
    private const string GIVEN_BY_OPTION = '{option} gave the folder name, which is kept on purpose';

    private const array PROVIDERS = ['tvdb' => 'TVDB', 'tmdb' => 'TMDB', 'imdb' => 'IMDb'];

    private readonly BatchLogPresenter $presenter;

    public function __construct(
        Config                                      $config,
        LoggerInterface                             $logger,
        ResultHandler                               $resultHandler,
        private readonly TitlePathResolver          $titlePathResolver,
        private readonly MediaTypeClassifier        $mediaTypeClassifier,
        private readonly MediaManagerPathRouter     $router,
        private readonly MediaManagerFolderRenamers $folderRenamers,
        private readonly MediaManagerPathContexts   $pathContexts,
        private readonly TitleFolderComparer        $comparer,
        private readonly MediaTitleFolderChoiceRepository  $keeps,
        private readonly TaskRunOptions             $taskRunOptions,
        BatchLogPresenter                           $presenter,
    ) {
        parent::__construct($config, $logger, $resultHandler);
        $this->presenter = $presenter;
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    /** Compares the title folder once, and gives the title's row and each of its files the verdict. */
    #[\Override]
    public function beforeBatch(BatchContext $batch): void
    {
        $files = array_values($batch->getTaskRunFiles());
        if ($files === []) {
            return;
        }
        $this->presenter->setShowItemPath(false);

        $first = $files[0];
        $titlePath = $this->titlePathResolver->getTitlePath($first->getRealPath());
        $kind = $titlePath === '' ? null : $this->mediaTypeClassifier->getMediaKind($titlePath);
        $outcome = match (true) {
            $titlePath === ''                                           => ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_TITLE_FOLDER)),
            $kind !== MediaKind::Series && $kind !== MediaKind::Movie   => ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NOT_SERIES_OR_MOVIE)),
            default                                                     => $this->titleOutcome($files, $titlePath),
        };
        if ($outcome->report !== null) {
            $this->reportUnit($first, $outcome->report);
        }
        foreach ($files as $file) {
            $batch->setOutcome($file, $outcome);
        }
    }

    /** The outcome of the title's row: a difference, a match, a skip or a request that failed. */
    /** @param list<TaskRunFile> $files the title's files */
    private function titleOutcome(array $files, string $titlePath): ProcessOutcome
    {
        $folder = basename($titlePath);
        $context = $this->pathContexts->contextFor($titlePath);
        $renamer = $this->router->serviceFor($this->folderRenamers, $titlePath, 'suggestTitleFolder');
        if ($context === null || $renamer === null) {
            return $this->differs($files, $titlePath, TitleFolderComparison::notManaged($folder), 'No Sonarr or Radarr connection holds this title');
        }
        $manager = $context->displayName();

        $suggested = $renamer->suggestTitleFolder($titlePath)->log($this->resultHandler, __METHOD__);
        if ($suggested->isNoOp() && $suggested->getFailureReason() === MediaManagerNoItemReason::HeldAtAnotherFolder) {
            return ProcessOutcome::skipped()->withReport(
                TaskSkip::of(self::HELD_ELSEWHERE, manager: $manager)->withDetail(FileReportDetail::output($suggested->getMessage())),
            );
        }
        if ($suggested->isNoOp() || $suggested->isInvalidArgumentFailure()) {
            return $this->differs($files, $titlePath, TitleFolderComparison::notManaged($folder), $manager . ' does not hold this title', $suggested->getMessage());
        }
        if ($suggested->isFailure()) {
            $failure = Result::commandFailure("The media manager did not answer for this title\n" . $manager)->withCause($suggested);
            return ProcessOutcome::failed()->withReport(FileReport::failure($failure));
        }

        $suggestion = $suggested->getValue();
        if (!$suggestion->supported) {
            return ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_FOLDER_FORMAT, manager: $manager));
        }
        $comparison = $this->comparer->compare($suggestion);
        if (!$comparison->differs()) {
            $this->logger->debug('Title folder matches: ' . LogText::path($titlePath), LogCategory::forClass(self::class));
            return ProcessOutcome::unchanged(TaskSkip::of(self::MATCHES, manager: $manager));
        }

        if ($suggestion->holdsAnotherTitle()) {
            return $this->differs($files, $titlePath, $comparison, WrongTitleHeldNotice::summary($suggestion, $manager), fix: WrongTitleHeldNotice::fix($suggestion, $manager));
        }

        return $this->differs($files, $titlePath, $comparison, $this->summary($comparison, $manager));
    }

    /**
     * Records the title's values on each of its files and returns its match with the report, or
     * the kept reason when the folder's name is kept and the run leaves kept names out. `fix` says
     * how to fix a difference no folder rename fixes.
     *
     * @param list<TaskRunFile> $files
     */
    private function differs(array $files, string $titlePath, TitleFolderComparison $comparison, string $summary, string $output = '', string $fix = ''): ProcessOutcome
    {
        $keep = $this->keepFor($titlePath);
        if ($keep !== null && $keep->hides($comparison) && !$this->includesKept()) {
            $option = $keep->givenByOptions();

            return ProcessOutcome::unchanged(match (true) {
                $option !== null     => TaskSkip::of(self::GIVEN_BY_OPTION, option: $option),
                $keep->isShortened() => TaskSkip::of(self::SHORTENED),
                default              => TaskSkip::of(self::KEPT),
            });
        }
        $this->logger->info('Title folder: ' . LogText::path($titlePath));
        $this->logger->info('Differences: ' . $comparison->labels() . '. Suggested folder: ' . (LogText::path($comparison->suggestedFolder ?? 'none')) . '.');

        $values = [
            self::RESULT_DIFFERENCES => $comparison->labels(),
            self::RESULT_PRIORITY    => $comparison->mostSerious()?->rank() ?? 0,
            self::RESULT_FOLDER      => $comparison->currentFolder,
            self::RESULT_SUGGESTED   => $comparison->suggestedFolder ?? '',
            self::RESULT_FOLDER_ID   => $comparison->folderId,
            self::RESULT_MANAGER_ID  => $comparison->managerId,
            self::RESULT_KEPT        => $keep !== null && $keep->folderName === $comparison->currentFolder ? self::keptValue($keep) : '',
        ];
        foreach ($files as $file) {
            $this->recordFileResult($file, null, $values);
        }

        $report = FileReport::summary($summary)->withDetail(FileReportDetail::tags(
            'Differences',
            array_map(static fn(TitleFolderDifference $kind): array => ['text' => $kind->label(), 'title' => $kind->description()], $comparison->kinds),
            FileReportTagTone::Found,
        ));
        if ($fix !== '') {
            $report = $report->withDetail(FileReportDetail::text($fix));
        }
        if ($comparison->suggestedFolder !== null) {
            $report = $report->withDetail(FileReportDetail::text('Suggested folder: ' . $comparison->suggestedFolder));
        }
        if ($output !== '') {
            $report = $report->withDetail(FileReportDetail::output($output));
        }

        return ProcessOutcome::matched()->withReport($report);
    }

    /** The report's first line, which names the most serious difference. */
    private function summary(TitleFolderComparison $comparison, string $manager): string
    {
        $provider = self::PROVIDERS[$comparison->idType] ?? 'The provider';

        return match ($comparison->mostSerious()) {
            TitleFolderDifference::IdChanged => sprintf('The folder names %s, and %s holds %s', $comparison->folderId, $manager, $comparison->managerId),
            TitleFolderDifference::IdMissing => sprintf('The folder name has no ID, and %s suggests %s', $manager, $comparison->suggestedFolder ?? ''),
            TitleFolderDifference::IdGoneAtSource => $comparison->replacementId !== null
                ? sprintf('%s replaced %s with %s-%s', $provider, $comparison->managerId, $comparison->idType, $comparison->replacementId)
                : sprintf('%s reports %s deleted at %s', $manager, $comparison->managerId, $provider),
            default => sprintf('%s suggests %s', $manager, $comparison->suggestedFolder ?? ''),
        };
    }

    /** The title's kept name, or null when it has none or the mark could not be read. */
    private function keepFor(string $titlePath): ?MediaTitleFolderChoice
    {
        $found = $this->keeps->findForTitlePath($titlePath)->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() ? $found->getValue() : null;
    }

    /** The Kept column's value, which says what gave the folder the name that is kept. */
    private static function keptValue(MediaTitleFolderChoice $keep): string
    {
        return match ($keep->reason) {
            MediaTitleFolderChoice::REASON_SHORTENED             => self::SHORTENED_VALUE,
            MediaTitleFolderChoice::REASON_CHARACTERS            => self::CHARACTERS_VALUE,
            MediaTitleFolderChoice::REASON_TITLE_LENGTH          => self::TITLE_LENGTH_VALUE,
            MediaTitleFolderChoice::REASON_CHARACTERS_AND_LENGTH => self::CHARACTERS_AND_LENGTH_VALUE,
            default                                              => self::KEPT_VALUE,
        };
    }

    private function includesKept(): bool
    {
        return Cast::toBool($this->taskRunOptions->get('include_kept', false), false);
    }

}
