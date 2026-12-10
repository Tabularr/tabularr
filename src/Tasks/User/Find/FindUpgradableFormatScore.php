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
use App\Core\Utils\Cast;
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
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LibraryLookups;
use App\Tasks\Facts\MediaManagerFiles;
use App\Tasks\Logging\BatchLogPresenter;

/** @return Result<ProcessOutcome> */
#[ReadsConnections(through: [MediaManagerFiles::class], one: 'its titles were not read', many: 'their titles were not read')]
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Upgradable', 'not_match' => 'At target'],
    key          : 'c15d4521',
    label        : 'Find Upgradable Format Score',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists files whose custom format score falls below the target by at least the minimum score gap.',
    icon         : 'fa-arrow-up',
    category     : 'find',
    defaults     : [
        'skip_processed' => false,
        'include_extensions'   => ['@video', '@disc'],
        'check_file_use' => false,
        'score_target'   => self::DEFAULT_SCORE_TARGET,
        'target_score'   => self::DEFAULT_TARGET_SCORE,
        'min_score_gap'  => self::DEFAULT_MIN_SCORE_GAP,
    ],
    optionsSchema: [
        [
            'key'         => 'score_target',
            'type'        => 'select',
            'label'       => 'Score Target',
            'description' => 'A file scoring below this is flagged. Profile cutoff is the cutoff format score of the title\'s quality profile, where Sonarr or Radarr stops upgrading.',
            'options'     => [
                ['value' => self::TARGET_CUTOFF, 'label' => 'Profile Cutoff'],
                ['value' => self::TARGET_FIXED, 'label' => 'Fixed Score'],
            ],
        ],
        [
            'key'         => 'target_score',
            'type'        => 'number',
            'label'       => 'Fixed Score',
            'description' => 'A file must reach this score when Score Target is Fixed Score.',
            'unit'        => 'points',
            'depends_on'  => 'score_target',
        ],
        [
            'key'         => 'min_score_gap',
            'type'        => 'number',
            'label'       => 'Minimum Score Gap',
            'description' => 'A file is flagged only when it is at least this many points below the target, so a near miss is not flagged.',
            'min'         => 1,
            'unit'        => 'points',
        ],
    ],
    resultLayout: [
        ['column' => 'mediamanager_file.custom_format_score'],
        ['column' => 'mediamanager_file.custom_formats'],
        ['column' => 'mediamanager_title.quality_profile'],
    ],
    mutatesFiles : false,
    requiredConnections: [ConnectionRole::MediaManager],
    connectionKinds: [MediaKind::Series, MediaKind::Movie],
)]
class FindUpgradableFormatScore extends AbstractBatchProcessor
{
    public const string TARGET_CUTOFF = 'cutoff';
    public const string TARGET_FIXED = 'fixed';
    public const string DEFAULT_SCORE_TARGET = self::TARGET_CUTOFF;
    public const int DEFAULT_TARGET_SCORE = 0;
    public const int DEFAULT_MIN_SCORE_GAP = 1;

    #[SkipReason(when: 'The library names no media manager, so there are no scores to read.', blocked: true)]
    private const string NO_MEDIA_MANAGER = 'No media manager is set for this library';

    #[SkipReason(when: 'The title\'s quality profile in Sonarr or Radarr has upgrades turned off, so a low score would never be replaced.')]
    private const string NO_UPGRADES = "The title's quality profile does not allow upgrades";

    #[SkipReason(when: 'Sonarr or Radarr lists no score for the file, such as a file it does not track.', blocked: true)]
    private const string NO_SCORE = '{manager} has no score for this file';
    private const string SCORES_NOT_READ = 'The custom format scores of this title could not be read';
    private const string ANSWER_WITHOUT_SCORES = 'The answer held no custom format scores.';
    private const string NO_SCORES_FROM = '%s listed the files of this title without them.';
    private const string PROFILE_NOT_READ = 'The quality profile of this title could not be read from %s';

    /**
     * The media manager connections this run could not read a title's scores from, by name.
     *
     * @var array<string, true>
     */
    private array $failedManagers = [];

    #[SkipReason(when: 'The title is a copy in another root folder, and Sonarr or Radarr holds its series or movie at the other folder. Its answer follows the reason.', blocked: true)]
    public const string HELD_ELSEWHERE = '{manager} holds this title at another folder';

    #[SkipReason(when: 'The file\'s custom format score reaches the target.')]
    private const string AT_TARGET = 'Score {score}, at or over the target of {target}';

    #[SkipReason(when: 'The file scores under the target by less than *Minimum Score Gap*.')]
    private const string NEAR_MISS = 'Score {score}, {gap} under the target of {target}, which is less than the Minimum Score Gap of {minimum}';

    public function __construct(
        Config           $config,
        LoggerInterface  $logger,
        ResultHandler    $resultHandler,
        private readonly LibraryLookups    $libraryLookups,
        private readonly MediaManagerFiles $mediaManagerFiles,
        private readonly DisplayUtils     $displayUtils,
        private readonly BatchLogPresenter $presenter,
        private readonly TaskRunOptions $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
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

        // A library with no media manager has no scores to read, so its files are not
        // compared rather than failed.
        $manager = $this->mediaManagerFiles->managerName($titlePath);
        if ($manager === null) {
            foreach ($taskRunFiles as $mi) {
                $batch->setOutcome($mi, ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_MEDIA_MANAGER)));
            }
            $batch->stopBatch();
            return;
        }

        $episodeFileScores = $this->mediaManagerFiles->fileFormatScores($titlePath);
        if ($episodeFileScores === null) {
            // A copy in a second root folder has no scores, because the media manager holds
            // its item at the other folder. Asking for its files tells that apart from a failure.
            $known = $this->mediaManagerFiles->knownFilePaths($titlePath);
            if ($this->mediaManagerFiles->heldElsewhere($known)) {
                foreach ($taskRunFiles as $mi) {
                    $batch->setOutcome($mi, ProcessOutcome::skipped()->withReport(
                        TaskSkip::of(self::HELD_ELSEWHERE, manager: $manager)->withDetail(FileReportDetail::output($known->getMessage())),
                    ));
                }
                $batch->stopBatch();
                return;
            }
            // Only the run's first such title of a connection writes a warning, because the
            // run's message names a connection that did not answer once.
            // The cause names the connection: a failed answer names it with why, and an answer
            // that came back without scores is named here.
            $failure = Result::commandFailure(self::SCORES_NOT_READ, $this->failureLevel($manager))->withCause(
                $known->isSuccess() ? Result::dependencyFailure(self::ANSWER_WITHOUT_SCORES . "\n" . sprintf(self::NO_SCORES_FROM, $manager)) : $known,
            );
            $this->resultHandler->log($failure, __METHOD__);
            foreach ($taskRunFiles as $mi) {
                $batch->setOutcome($mi, ProcessOutcome::failed()->withReport(FileReport::failure($failure)));
            }
            $batch->stopBatch();
            return;
        }

        $qualityProfile = $this->mediaManagerFiles->qualityCutoff($titlePath);
        if ($qualityProfile === null) {
            foreach ($taskRunFiles as $mi) {
                $batch->setOutcome($mi, ProcessOutcome::failed()->withReport(FileReport::summary(sprintf(self::PROFILE_NOT_READ, $manager))));
            }
            $batch->stopBatch();
            return;
        }

        if (!$qualityProfile['upgrade_allowed']) {
            foreach ($taskRunFiles as $mi) {
                $batch->setOutcome($mi, ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_UPGRADES)));
            }
            $batch->stopBatch();
            return;
        }

        $batch->setBatchDataValue('episodeFileScores', $episodeFileScores);
        $batch->setBatchDataValue('targetScore', $this->targetScore($qualityProfile['cutoff_format_score']));
    }

    /**
     * The score a file is measured against: the profile's cutoff format score, or the fixed
     * score the run names.
     */
    private function targetScore(int $cutoffFormatScore): int
    {
        $target = Cast::toString(
            $this->taskRunOptions->get('score_target', self::DEFAULT_SCORE_TARGET),
            self::DEFAULT_SCORE_TARGET,
        );
        if ($target !== self::TARGET_FIXED) {
            return $cutoffFormatScore;
        }
        return Cast::toInt(
            $this->taskRunOptions->get('target_score', self::DEFAULT_TARGET_SCORE),
            self::DEFAULT_TARGET_SCORE,
        );
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $batch = $this->getCurrentBatchContext();
        $realPath = $taskRunFile->getRealPath();

        $episodeFileScores = $batch->getBatchDataValue('episodeFileScores', []);
        /** @var array<string, array{totalScore: int, breakdown: array<int, array{name: string, score: int}>}> $episodeFileScores */
        $targetScore = $batch->getBatchDataValue('targetScore', 0);
        /** @var int $targetScore */

        if (!isset($episodeFileScores[$realPath])) {
            $manager = $this->mediaManagerFiles->managerName($realPath) ?? 'The media manager';
            return ItemResult::unchanged(TaskSkip::of(self::NO_SCORE, manager: $manager));
        }

        $data = $episodeFileScores[$realPath];
        $totalScore = (int) ($data['totalScore'] ?? 0);

        // Report the files at least the minimum gap below the target.
        $minGap = max(1, Cast::toInt(
            $this->taskRunOptions->get('min_score_gap', self::DEFAULT_MIN_SCORE_GAP),
            self::DEFAULT_MIN_SCORE_GAP,
        ));
        if ($targetScore - $totalScore < $minGap) {
            return ItemResult::unchanged($totalScore < $targetScore
                ? TaskSkip::of(
                    self::NEAR_MISS,
                    score: CountFormatter::format($totalScore),
                    gap: CountFormatter::format($targetScore - $totalScore),
                    target: CountFormatter::format($targetScore),
                    minimum: CountFormatter::format($minGap),
                )
                : TaskSkip::of(self::AT_TARGET, score: CountFormatter::format($totalScore), target: CountFormatter::format($targetScore)));
        }

        $this->presenter->infoFilePath(
            $this->displayUtils->color("dark gray")
            . $taskRunFile->getRealPath()
            . $this->displayUtils->colorReset(),
        );

        $breakdown = $data['breakdown'] ?? [];
        if (empty($breakdown)) {
            $this->logger->info(
                'The file can be upgraded: its format score of ' . $totalScore . ' is below the target of ' . $targetScore . ', with no matching custom formats.',
            );
            return Result::successWithObject(ProcessOutcome::matched()->withReport(FileReport::summary('No custom format matches, under the target of ' . CountFormatter::format($targetScore))), 'Upgradeable (no matching formats).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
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

        $this->logger->info(
            'The file has a format score of ' . $totalScore . ', below its target of ' . $targetScore . ' by ' . ($targetScore - $totalScore) . '.',
        );

        if (!empty($zeroNames)) {
            $this->logger->verbose('Zero Scores: ' . implode(', ', array_map(LogText::name(...), $zeroNames)));
        }

        foreach ($nonZeroItems as $item) {
            $this->logger->debug(sprintf(
                '  - %s => %s',
                LogText::name($item['name']),
                $this->displayUtils->color('light blue')
                . $item['score']
                . $this->displayUtils->colorReset(),
            ));
        }
        $report = FileReport::summary('Score ' . CountFormatter::format($totalScore) . ', ' . CountFormatter::format($targetScore - $totalScore)
            . ' under the target of ' . CountFormatter::format($targetScore))
            ->withDetail(FileReportDetail::tags('Matching formats', array_map(
                static fn(array $item): array => ['text' => $item['name'] . ': ' . CountFormatter::format($item['score']), 'title' => ''],
                array_values($breakdown),
            ), FileReportTagTone::Found));
        return Result::successWithObject(ProcessOutcome::matched()->withReport($report), 'Upgradeable format score.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
