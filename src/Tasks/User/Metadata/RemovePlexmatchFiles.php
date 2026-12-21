<?php

declare(strict_types=1);

namespace App\Tasks\User\Metadata;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\PlexmatchWarnings;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Plexmatch\PlexmatchCarry;
use App\MediaServer\Plexmatch\PlexmatchDisk;
use App\MediaServer\Plexmatch\PlexmatchLeftovers;
use App\MediaServer\Plexmatch\PlexmatchRecord;
use App\MediaServer\Plexmatch\PlexmatchResult;
use App\MediaServer\Plexmatch\PlexmatchRun;
use App\MediaServer\Plexmatch\PlexmatchRunFactory;
use App\MediaServer\Plexmatch\PlexmatchText;
use App\Tasks\Batch\Contracts\SettlesFoundPathsInterface;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Takes the app's `.plexmatch` files away, so Plex shows each file by its own number again. One
 * someone else wrote or changed stays. One that was left in a folder with no video is deleted, and
 * no server is asked.
 */
#[Task(
    resultProfile: TaskResultProfile::Metadata,
    changeVerb   : 'removed',
    resultWords  : ['noun' => '.plexmatch file', 'nouns' => '.plexmatch files'],
    key          : '7338df0c',
    label        : 'Remove .plexmatch Files',
    writesFiles  : true,
    schedulable  : Schedulable::UndoesAChoice,
    triggerable  : Triggerable::UndoesAChoice,
    description  : 'Each .plexmatch that Tabularr wrote is emptied, Plex scans the series, and the file is then deleted. Plex shows the series by its files\' own numbers again, and a file someone else wrote or changed stays. One that was left in a folder with no video is deleted too.',
    icon         : 'fa-file-circle-minus',
    category     : 'metadata',
    defaults     : [
        'include_extensions'       => ['@video'],
        'skip_processed'     => false,
        'check_file_use'     => false,
        self::OPTION_SAVE    => self::DEFAULT_SAVE,
        self::OPTION_REFRESH => self::DEFAULT_REFRESH,
    ],
    optionsSchema: [
        [
            'key'         => self::OPTION_SAVE,
            'type'        => 'checkbox',
            'label'       => 'Keep Watch History',
            'description' => 'Watched state, counts, and positions of each series are kept and put back, because files that change season can trade theirs. The Plex connection needs Allow Writing Watch History.',
            'help'        => ['topic' => 'subject:remove-plexmatch-keeps-watch-history', 'label' => 'Why keep watch history?'],
        ],
        [
            'key'         => self::OPTION_REFRESH,
            'type'        => 'checkbox',
            'label'       => 'Scan Series in Plex',
            'description' => 'Plex scans each series folder after its file is emptied, and the file is then deleted. When this is off, the emptied file stays in the folder until a later run has Plex scan the series.',
        ],
    ],
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    hiddenSharedOptions: ['ask_connections_to_rescan', 'rename_in_media_manager', 'update_version_tag'],
    notice       : self::NOTICE,
    requiredConnections: [ConnectionRole::MediaServer],
    connectionKinds: [MediaKind::Series],
    reportUnit: ReportUnit::Title,
)]
final class RemovePlexmatchFiles extends AbstractPlexmatchTask implements SettlesFoundPathsInterface
{
    #[SkipReason(when: 'A .plexmatch was left in a folder with no video, and the folder got a video, or the file was changed or deleted, before the run reached it.')]
    private const string NO_LONGER_LEFT = 'The file is no longer alone in its folder';

    /** @var array<string, PlexmatchRecord> the files left in a folder with no video, by path */
    private array $left = [];

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        TitlePathResolver $titlePathResolver,
        PlexmatchRunFactory $runs,
        PlexmatchWarnings $plexmatchWarnings,
        TaskRunOptions $taskRunOptions,
        private readonly PlexmatchLeftovers $leftovers,
        private readonly PlexmatchCarry $carry,
    ) {
        parent::__construct($config, $logger, $resultHandler, $titlePathResolver, $runs, $plexmatchWarnings, $taskRunOptions);
    }

    /** A run of named files, or one narrowed by an option, takes what was left of its series, and any other what its folders hold. */
    #[\Override]
    protected function filesBeyond(array $titlePaths): array
    {
        $this->left = [];
        $folders = match (true) {
            $this->isNarrowed()                          => [],
            $this->runOptions->getDirectories() === []   => null,
            default                                      => array_values($this->runOptions->getDirectories()),
        };
        $found = $this->leftovers->among($folders, $titlePaths)->log($this->resultHandler, __METHOD__);
        foreach ($found->isSuccess() ? $found->getValue() : [] as $record) {
            $this->left[PlexmatchDisk::path($record->folder)] = $record;
        }

        return array_map(strval(...), array_keys($this->left));
    }

    private function isNarrowed(): bool
    {
        return [] !== [
            ...array_values($this->runOptions->getFiles()),
            ...array_values($this->runOptions->getIncludePaths()),
            ...array_values($this->runOptions->getExcludePaths()),
            ...array_values($this->runOptions->getIncludeFilenames()),
            ...array_values($this->runOptions->getExcludeFilenames()),
            ...array_values($this->runOptions->getRequiredTitleTags()),
            ...array_values($this->runOptions->getExcludedTitleTags()),
            ...array_values($this->runOptions->getFilters()),
        ];
    }

    /** A `.plexmatch` is no media file, so it is settled here and no row is made for it. */
    #[\Override]
    public function settlePath(string $path): ?ProcessOutcome
    {
        $record = $this->left[$path] ?? null;
        if ($record === null) {
            return null;
        }
        if (!$this->leftovers->isLeft($record)) {
            return ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_LONGER_LEFT));
        }
        if ($this->runOptions->isDryRun()) {
            return ProcessOutcome::wouldChange()->withReport(FileReport::summary('Would delete the file, which was left in a folder with no video'));
        }
        $removed = $this->carry->takeAway($record->folder)->log($this->resultHandler, __METHOD__);

        return $removed->isFailure()
            ? ProcessOutcome::failed()->withReport(FileReport::failure(Result::fileSystemFailure('The .plexmatch could not be deleted')->withCause($removed)->withCategory(LogCategory::forClass(self::class))))
            : new ProcessOutcomeBuilder()->recordMetadataChange(MetadataChangeFact::sidecarWritten(PlexmatchText::FILE_NAME))
                ->report(FileReport::summary('Deleted the file, which was left in a folder with no video')->withDetail(FileReportDetail::text('Plex was not asked, because it holds no file of that folder.')))
                ->build();
    }

    #[\Override]
    protected function processSeries(PlexmatchRun $run, string $titlePath, TaskRunFile $taskRunFile): PlexmatchResult
    {
        return $run->remove($titlePath, function () use ($titlePath, $taskRunFile): ?Result {
            $claim = $this->claimFileForMutation($taskRunFile, $this->seriesFilesAlong($titlePath, $taskRunFile));

            return $claim->isFailureOrNoOp() ? $claim : null;
        });
    }

    #[\Override]
    protected function saveReason(): string
    {
        return 'Remove .plexmatch Files, before the change';
    }
}
