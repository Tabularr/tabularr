<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Facts\LibraryLookups;
use App\Tasks\Facts\MediaManagerFiles;
use App\Tasks\Logging\BatchLogPresenter;

#[ReadsConnections(through: [MediaManagerFiles::class], one: 'its titles were not read', many: 'their titles were not read')]
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Inspection,
    key          : '4517b819',
    label        : 'Show Custom Format Score',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Shows each file\'s custom format score in Sonarr or Radarr, with the formats that add or take points.',
    icon         : 'fa-star',
    category     : 'find',
    defaults     : [
        'skip_processed' => false,
        'check_file_use' => false,
        'include_extensions'   => ['@video', '@disc'],
    ],
    optionsSchema: [],
    resultColumns: [
        ['key' => 'score', 'label' => 'Total Score', 'type' => 'integer', 'scope' => 'file'],
        ['key' => 'scoring_formats', 'label' => 'Scoring Formats', 'type' => 'text', 'scope' => 'file'],
    ],
    resultLayout: [
        ['column' => 'title.title'],
        ['result' => 'score'],
        ['result' => 'scoring_formats'],
    ],
    mutatesFiles : false,
    requiredConnections: [ConnectionRole::MediaManager],
    connectionKinds: [MediaKind::Series, MediaKind::Movie],
)]
class ShowCustomFormatScore extends AbstractBatchProcessor
{
    #[SkipReason(when: 'Sonarr or Radarr lists no score for the file, such as a file it does not track.', blocked: true)]
    private const string NO_SCORE = '{manager} has no score for this file';
    private const string SCORES_NOT_READ = 'The custom format scores of this title could not be read';
    private const string ANSWER_WITHOUT_SCORES = 'The answer held no custom format scores.';
    private const string NO_SCORES_FROM = '%s listed the files of this title without them.';

    /**
     * The media manager connections this run could not read a title's scores from, by name.
     *
     * @var array<string, true>
     */
    private array $failedManagers = [];

    #[SkipReason(when: 'The library names no media manager, so there are no scores to read.', blocked: true)]
    private const string NO_MEDIA_MANAGER = 'No media manager is set for this library';

    #[SkipReason(when: 'The title is a copy in another root folder, and Sonarr or Radarr holds its series or movie at the other folder. Its answer follows the reason.', blocked: true)]
    private const string HELD_ELSEWHERE = '{manager} holds this title at another folder';

    #[SkipReason(when: 'Sonarr or Radarr scores the file and no custom format matches it.')]
    private const string NO_FORMATS = 'No custom format matches, score {score}';

    #[SkipReason(when: 'Sonarr or Radarr scores the file. The details name each format that adds or takes points.')]
    private const string SCORE = 'Score {score}';

    public function __construct(
        Config           $config,
        LoggerInterface  $logger,
        ResultHandler    $resultHandler,
        private readonly LibraryLookups    $libraryLookups,
        private readonly MediaManagerFiles $mediaManagerFiles,
        private readonly DisplayUtils     $displayUtils,
        private readonly BatchLogPresenter $presenter,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    #[\Override]
    public function beforeBatch(BatchContext $batch): void
    {
        // This task reports per title, so the per-file banner stays off. Banner visibility
        // is per-run state, and the presenter resets it at every run start.
        $this->presenter->setShowItemPath(false);

        $taskRunFiles = $batch->getTaskRunFiles();

        if (empty($taskRunFiles)) {
            $batch->stopBatch();
            return;
        }

        $titlePath = $this->libraryLookups->titlePath($taskRunFiles[0]->getRealPath());

        $manager = $this->mediaManagerFiles->managerName($titlePath);
        if ($manager === null) {
            foreach ($taskRunFiles as $taskRunFile) {
                $batch->setOutcome($taskRunFile, ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_MEDIA_MANAGER)));
            }
            $batch->stopBatch();
            return;
        }

        $episodeFileScores = $this->mediaManagerFiles->fileFormatScores($titlePath);
        if ($episodeFileScores === null) {
            // Asking for the title's files tells a title the media manager does not hold, and
            // a copy it holds at another folder, apart from an answer that failed.
            $known = $this->mediaManagerFiles->knownFilePaths($titlePath);
            $outcome = match (true) {
                $this->mediaManagerFiles->heldElsewhere($known) => ProcessOutcome::skipped()->withReport(
                    TaskSkip::of(self::HELD_ELSEWHERE, manager: $manager)->withDetail(FileReportDetail::output($known->getMessage())),
                ),
                $known->isNoOp() => ProcessOutcome::unchanged(TaskSkip::of(self::NO_SCORE, manager: $manager)),
                default          => ProcessOutcome::failed()->withReport(FileReport::failure($this->noScores($known, $manager))),
            };
            foreach ($taskRunFiles as $taskRunFile) {
                $batch->setOutcome($taskRunFile, $outcome);
            }
            $batch->stopBatch();
            return;
        }
        $batch->setBatchDataValue('episodeFileScores', $episodeFileScores);
    }

    /**
     * The failure each file of the title reports when the scores could not be read. The first
     * line is fixed so the monitor groups every such title, and the cause names the media manager
     * connection. Only the run's first such title of a connection writes a warning, because the
     * run's message names a connection that did not answer once, and the rest go to the task log.
     *
     * @param Result<list<string>> $known
     * @return Result<never>
     */
    private function noScores(Result $known, string $manager): Result
    {
        // The cause names the connection: a failed answer names it with why, and an answer
        // that came back without scores is named here.
        $failure = Result::commandFailure(self::SCORES_NOT_READ, $this->failureLevel($manager))->withCause(
            $known->isSuccess() ? Result::dependencyFailure(self::ANSWER_WITHOUT_SCORES . "\n" . sprintf(self::NO_SCORES_FROM, $manager)) : $known,
        );

        return $failure->log($this->resultHandler, __METHOD__);
    }

    /** Each run starts with no connection that failed a title, because a run's options are set before its discovery. */
    #[\Override]
    public function prepareDiscovery(): Result
    {
        $this->failedManagers = [];

        return parent::prepareDiscovery();
    }

    /** A warning for the first title a media manager could not answer for in this run, and debug for the rest. */
    private function failureLevel(string $manager): LogLevel
    {
        $first = !isset($this->failedManagers[$manager]);
        $this->failedManagers[$manager] = true;

        return $first ? LogLevel::Warning : LogLevel::Debug;
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $realPath = $taskRunFile->getRealPath();
        $batch = $this->getCurrentBatchContext();

        /** @var array<string, array{totalScore: int, breakdown: array<int, array{name: string, score: int}>}> $episodeFileScores */
        $episodeFileScores = $batch->getBatchDataValue('episodeFileScores');

        if (!isset($episodeFileScores[$realPath])) {
            $manager = $this->mediaManagerFiles->managerName($realPath);
            return $manager === null
                ? ItemResult::skipped(TaskSkip::of(self::NO_MEDIA_MANAGER))
                : ItemResult::unchanged(TaskSkip::of(self::NO_SCORE, manager: $manager));
        }

        $data = $episodeFileScores[$realPath];

        $this->logger->info('');
        $this->logger->info('File: ' . LogText::path($realPath));

        $breakdown = $data['breakdown'];
        $this->recordFileResult($taskRunFile, null, [
            'score'           => $data['totalScore'],
            'scoring_formats' => self::scoringFormats($breakdown),
        ]);
        if (empty($breakdown)) {
            $this->logger->info('The file has a format score of ' . $data['totalScore'] . ', with no matching custom formats.');
            return ItemResult::unchanged(TaskSkip::of(self::NO_FORMATS, score: CountFormatter::format($data['totalScore'])));
        }

        // Group the zero-score items and collect the non-zero ones for individual
        // display.
        $zeroNames = [];
        $nonZeroItems = [];

        foreach ($breakdown as $item) {
            $name = (string) ($item['name'] ?? 'unknown');
            $score = (int) ($item['score'] ?? 0);

            if ($score === 0) {
                $zeroNames[] = $name;
            } else {
                $nonZeroItems[] = ['name' => $name, 'score' => $score];
            }
        }

        // Log the zero scores on one line, when there are any.
        if (!empty($zeroNames)) {
            $this->logger->info('The file has a format score of ' . $data['totalScore'] . '. Formats worth zero points: ' . implode(', ', array_map(LogText::name(...), $zeroNames)) . '.');
        }

        // Print the non-zero items one per line.
        foreach ($nonZeroItems as $item) {
            $this->logger->info(sprintf(
                'Format %s contributes %s points.',
                LogText::name($item['name']),
                $this->displayUtils->color('light blue')
                . $item['score'] . $this->displayUtils->colorReset(),
            ));
        }
        $report = TaskSkip::of(self::SCORE, score: CountFormatter::format($data['totalScore']));
        if ($nonZeroItems !== []) {
            $report = $report->withDetail(FileReportDetail::tags('Scoring formats', array_map(
                static fn(array $item): array => ['text' => $item['name'] . ': ' . CountFormatter::format($item['score']), 'title' => ''],
                $nonZeroItems,
            ), FileReportTagTone::Fact));
        }
        return ItemResult::unchanged($report);
    }

    /**
     * The formats that add or take points, each with its score, joined by " | " for the results'
     * one column, such as "Anime Web Tier 04: 1,350 | AAC: 100". A format worth zero points is
     * left out, as the task monitor leaves it out.
     *
     * @param array<int, array{name: string, score: int}> $breakdown
     */
    private static function scoringFormats(array $breakdown): string
    {
        $parts = [];
        foreach ($breakdown as $item) {
            if ($item['score'] !== 0) {
                $parts[] = $item['name'] . ': ' . CountFormatter::format($item['score']);
            }
        }

        return implode(' | ', $parts);
    }
}
