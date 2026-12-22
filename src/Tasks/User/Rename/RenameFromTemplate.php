<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Config;
use App\Config\Model\SonarrSeriesType;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\RowReference;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaFileRepository;
use App\Library\Rename\FilenameTemplate;
use App\Library\Rename\NamingFormats;
use App\Library\Rename\TemplateDetailedMediaInfoNeed;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaManager\SeriesTypes\SeriesTypes;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Batch\Contracts\CarriesSidecarsInterface;
use App\Tasks\Batch\Contracts\KeepsFilesTogetherInterface;
use App\Tasks\Batch\Contracts\KeepsItsOwnUndoListInterface;
use App\Tasks\Batch\Contracts\OrdersFoundFilesInterface;
use App\Tasks\Batch\Contracts\UsesDetailedMediaInfoInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\SkipsSearchMatchedTitles;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\RenamePlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\User\Manage\MovedAlong;
use App\Tasks\User\Manage\RenameFiles;

/**
 * Rebuilds filenames from the Naming Formats, a Template rename preset, or a raw Sonarr-style
 * template. With no preset and no template, an episode is named with the format of the type Sonarr
 * gives its series and a movie with the Standard Movie Format, see {@see NamingFormats}, and a file
 * of another kind keeps its name. A series whose type the library does not hold yet is read from
 * Sonarr first, and its files are skipped when Sonarr does not answer.
 *
 * It drives {@see RenameFiles} in template plan mode so render and accounting stay one
 * path. A missing required season or episode, or a name collision, skips that file. A
 * video's subtitles and other sidecars take its new name. The run takes its files in the order
 * {@see orderFoundFiles()} gives, so names that move along are each free in turn.
 *
 * @return Result<ProcessOutcome>
 */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key          : 'edf12298',
    label        : 'Rename from Template',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    renamesOnly  : true,
    description  : 'Each filename is rebuilt from a template: the ' . NameMark::OPEN . 'Naming Formats' . NameMark::CLOSE . ' on the ' . NameMark::OPEN . 'File Naming' . NameMark::CLOSE . ' settings page, a ' . NameMark::OPEN . 'Template Preset' . NameMark::CLOSE . ', or a template you type.',
    changeVerb   : 'renamed',
    icon         : 'fa-pen',
    category     : 'rename',
    defaults     : [
        'skip_processed' => false,
        'preset_id'      => '',
        'template'       => '',
        LongNamesTaskOption::KEY => LongNamesTaskOption::APP_SETTING,
        self::OPTION_RENAME_TITLE_FOLDERS => false,
    ],
    optionsSchema: [
        [
            'key'         => 'preset_id',
            'type'        => 'select',
            RowReference::KEY => RowReference::RenamePreset,
            'label'       => 'Template Preset',
            'description' => 'Each file is named with this Template rename preset. With no preset and no ' . NameMark::OPEN . 'Filename Template' . NameMark::CLOSE . ', each file is named with the ' . NameMark::OPEN . 'Naming Formats' . NameMark::CLOSE . ' on the ' . NameMark::OPEN . 'File Naming' . NameMark::CLOSE . ' settings page.',
            'options'     => [
                ['value' => '', 'label' => 'Choose…'],
            ],
        ],
        [
            'key'         => 'template',
            'type'        => 'text',
            'label'       => 'Filename Template',
            'description' => 'Each file is named with this Sonarr-style template when no ' . NameMark::OPEN . 'Template Preset' . NameMark::CLOSE . ' is set, such as {Series Title} - S{season:00}E{episode:00}.',
        ],
        LongNamesTaskOption::FIELD,
        [
            'key'         => self::OPTION_RENAME_TITLE_FOLDERS,
            'type'        => 'checkbox',
            'label'       => 'Rename Title Folders',
            'description' => 'Each title folder is renamed too, as ' . NameMark::OPEN . 'Rename Title Folders from Template' . NameMark::CLOSE . ' renames it. The whole folder moves with every file in it.',
            'folded'      => true,
        ],
    ],
    offersUndo : true,
    mutatesFiles : true,
    hiddenSharedOptions: ['update_version_tag'],
    leavesDiscTreesWhole: true,
)]
class RenameFromTemplate extends AbstractBatchProcessor implements KeepsItsOwnUndoListInterface, OrdersFoundFilesInterface, KeepsFilesTogetherInterface, CarriesSidecarsInterface, UsesDetailedMediaInfoInterface
{
    // RenameFiles names this run's files and gives its reason for a title whose only match is a
    // search match, so the run declares that reason too, which counts the file as blocked and lists
    // the reason on this task's manual page.
    use SkipsSearchMatchedTitles;

    public const string OPTION_RENAME_TITLE_FOLDERS = 'rename_title_folders';

    #[SkipReason(when: 'The file has no library record, as when no library scan has found it yet, so the template has no title, season, or episode to fill in.', blocked: true)]
    private const string NOT_IN_LIBRARY = 'The file is not in the library';

    #[SkipReason(when: 'The run names files with the Naming Formats, Sonarr manages the series, and Tabularr does not know yet whether the series is Standard, Daily, or Anime, and Sonarr did not answer when the run asked or did not find the series at its folder. The file would otherwise be named with the wrong format.', blocked: true)]
    private const string SERIES_TYPE_NOT_READ = 'Sonarr did not say whether the series is Standard, Daily, or Anime';

    private string $template = '';

    /**
     * The template of each Naming Format that names a file, by its value, when the run has no
     * preset and no template of its own, or empty when it has one.
     *
     * @var array<string, array{template: string, label: string}>
     */
    private array $namingFormatTemplates = [];

    /** What the run's template reads that a fast MediaInfo read can get wrong, worked out once a run. */
    private ?DetailedMediaInfoNeed $detailedNeed = null;

    /** The Template Preset's name, or empty for a template typed into the run. */
    private string $presetName = '';

    /** @var array<string, mixed>|null */
    private ?array $rules = null;

    /**
     * The type of each series the run named a file of with the Naming Formats, by the on-disk key of
     * its title folder, or the message that says why it is not known, so Sonarr is asked about a
     * series once.
     *
     * @var array<string, SonarrSeriesType|string>
     */
    private array $seriesTypes = [];

    /** The plan of the batch's title folder when Rename Title Folders is on, or null. */
    private ?TitleFolderTemplatePlan $folderPlan = null;

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly UiPresetRepository $uiPresetRepository,
        private readonly TaskPlanRegistry $taskPlanRegistry,
        private readonly RenameFiles $renameFiles,
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly NamingFormats $namingFormats,
        private readonly TitleFolderTemplateRename $titleFolders,
        private readonly SeriesTypes $seriesTypeReader,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * Resolves the template string from exactly one of preset_id or template.
     *
     * @return Result<null>
     */
    #[\Override]
    public function prepareDiscovery(): Result
    {
        $this->template = '';
        $this->namingFormatTemplates = [];
        $this->detailedNeed = null;
        $this->presetName = '';
        $this->rules = null;
        $this->seriesTypes = [];
        $this->renameFiles->forgetRings();

        $presetId = $this->presetId();
        $template = trim(Cast::toString($this->taskRunOptions->get('template', '')));
        $hasPreset = $presetId > 0;
        $hasTemplate = $template !== '';

        if ($hasPreset && $hasTemplate) {
            return Result::invalidArgumentFailure(
                'A Template preset and a filename template cannot be set together.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if (!$hasPreset && !$hasTemplate) {
            foreach (NamingFormats::fileFormats() as $format) {
                $this->namingFormatTemplates[$format->value] = ['template' => $this->namingFormats->format($format), 'label' => $format->label()];
            }
            $this->logger->debug(NameMark::fromStars('prepareDiscovery: using the *Naming Formats*.'), LogCategory::forClass(self::class));

            return Result::success(NameMark::fromStars('The *Naming Formats* name the files.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if ($hasTemplate) {
            $this->template = $template;
            $this->logger->debug('prepareDiscovery: using raw template.', LogCategory::forClass(self::class));

            return Result::success('Template string accepted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $loaded = $this->uiPresetRepository->getRenamePresetById($presetId)
            ->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return $loaded;
        }

        $preset = $loaded->getValue();
        if (!$preset instanceof UiPreset) {
            return Result::invalidArgumentFailure('Unknown rename preset.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $mode = Cast::toString($preset->config['mode'] ?? '');
        if ($mode !== 'template') {
            return Result::invalidArgumentFailure(
                NameMark::fromStars('That preset is a *Rules* preset, not a Template preset.'),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $presetTemplate = trim(Cast::toString($preset->config['template'] ?? ''));
        if ($presetTemplate === '') {
            return Result::invalidArgumentFailure(
                NameMark::fromStars('That *Template Preset* has no template string.'),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $this->template = $presetTemplate;
        $this->presetName = $preset->name;
        $rules = $preset->config['rules'] ?? null;
        if (is_array($rules)) {
            $normalized = [];
            foreach ($rules as $key => $value) {
                $normalized[Cast::toString($key)] = $value;
            }
            $this->rules = $normalized;
        }
        $this->logger->debug('prepareDiscovery: using preset ' . $presetId . '.', LogCategory::forClass(self::class));

        return Result::success('Template preset accepted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The found files in an order in which each file's new name is free when its turn comes,
     * so a template that moves names along, such as episode 1 to 2 and 2 to 3, renames every
     * file. The engine gives each file a batch of its own by default, and each batch seeds a plan
     * of its own files alone, so the order is settled here, over every file the run found, and the
     * files that trade names go in one batch, see {@see filesKeptTogether()}. When the database does
     * not answer about a file, the files keep the order they were found in, and each file's own
     * batch then meets the same failure.
     *
     * @param list<string> $files
     * @return list<string>
     */
    #[\Override]
    public function orderFoundFiles(array $files): array
    {
        $entries = [];
        foreach ($files as $path) {
            $row = $this->mediaFileRepository->findLiveFileByPath($path)->log($this->resultHandler, __METHOD__);
            if ($row->isFailure()) {
                return $files;
            }
            $mediaFileId = RowCast::int($row->getValue()['media_file_id'] ?? null);
            if ($mediaFileId > 0) {
                $entries[] = ['media_file_id' => $mediaFileId, 'path' => $path];
            }
        }
        if (count($entries) < 2 || !$this->seedPlan($entries)) {
            $this->taskPlanRegistry->clear();

            return $files;
        }
        $ordered = $this->renameFiles->orderFreedFirst($files);
        $this->taskPlanRegistry->clear();

        return $ordered;
    }

    /** The files that trade names, as {@see orderFoundFiles()} found them, because they get their names in one step. */
    #[\Override]
    public function filesKeptTogether(): array
    {
        return $this->renameFiles->ringsFound();
    }

    /**
     * The fields the run's template fills a name from, so a file whose fast read can hide one
     * of them is renamed only once its Detailed MediaInfo is read.
     */
    #[\Override]
    public function detailedMediaInfoNeed(TaskRunFile $taskRunFile): DetailedMediaInfoNeed
    {
        if (!$this->namesFiles()) {
            return DetailedMediaInfoNeed::none();
        }

        return $this->detailedNeed ??= TemplateDetailedMediaInfoNeed::of(FilenameTemplate::parse(
            $this->namingFormatTemplates === [] ? $this->template : implode(' ', array_column($this->namingFormatTemplates, 'template')),
        ));
    }

    #[\Override]
    public static function detailedMediaInfoLabelTitle(): string
    {
        return "Waits for a file's Detailed MediaInfo before it renames the file when the template has an audio codec, audio channels, or dynamic range token, because a fast read can get those wrong. A token that names a column, such as the frame rate, waits too.";
    }

    /** A run that renames title folders takes a title at a time, so each folder moves after its files are named. */
    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return $this->renamesTitleFolders() ? BatchMode::TITLE : parent::getDefaultBatchMode();
    }

    #[\Override]
    public function beforeBatch(BatchContext $batch): void
    {
        $this->taskPlanRegistry->clear();
        $this->folderPlan = null;
        if ($this->renamesTitleFolders() && !$this->planTitleFolder($batch)) {
            return;
        }

        $entries = [];
        foreach ($batch->getTaskRunFiles() as $taskRunFile) {
            $mediaFileId = $taskRunFile->getMediaFileId() ?? 0;
            if ($mediaFileId <= 0) {
                continue;
            }
            $entries[] = ['media_file_id' => $mediaFileId, 'path' => $taskRunFile->getRealPath()];
        }

        if ($entries === [] || !$this->namesFiles()) {
            $this->logger->debug('beforeBatch: no library files to rename.', LogCategory::forClass(self::class));

            return;
        }

        if ($this->seedPlan($entries)) {
            $this->logger->debug('beforeBatch: seeded template plan for ' . CountFormatter::withNoun(count($entries), 'file', 'files') . '.', LogCategory::forClass(self::class));
        }
    }

    /**
     * Plans the batch's title folder, and answers whether its files go on to be renamed. A file of
     * the title in use defers every file of the batch, so nothing of the title changes while
     * another program writes to it, and a retry renames the files and the folder together.
     */
    private function planTitleFolder(BatchContext $batch): bool
    {
        $files = $batch->getTaskRunFiles();
        if ($files === []) {
            return true;
        }
        $plan = $this->titleFolders->plan(
            $this->titleFolders->titlePathOf($files[0]->getRealPath()),
            array_values(array_map(static fn(TaskRunFile $file): int => $file->getMediaFileId() ?? 0, $files)),
            false,
            false,
        );
        $this->folderPlan = $plan;
        if (!$this->runOptions->isCheckFileUse() || !$this->titleFolders->holdIfInUse($plan) || $plan->inUsePath === null || $plan->inUseVerdict === null) {
            return true;
        }
        $deferral = TitleFolderFileUse::deferral($plan->inUsePath, $plan->inUseVerdict);
        foreach ($files as $file) {
            $batch->setOutcome($file, $deferral);
        }
        $batch->stopBatch();

        return false;
    }

    /**
     * Renames the batch's title folder once its files have their new names, when Rename Title
     * Folders is on. Each file's new name is stored first, so the stored paths that follow the
     * folder are the new ones, and each file's report says what happened to its folder.
     */
    #[\Override]
    protected function afterBatch(BatchContext $batch): void
    {
        $plan = $this->folderPlan;
        $this->folderPlan = null;
        if ($plan === null || !$batch->shouldContinueBatch()) {
            return;
        }
        $detail = $this->titleFolderDetail($plan, $batch);
        if ($detail === null) {
            return;
        }
        foreach ($batch->getTaskRunFiles() as $file) {
            $outcome = $batch->getOutcome($file);
            if ($outcome === null || $outcome->isDeferred()) {
                continue;
            }
            $report = $outcome->report ?? FileReport::summary($plan->moved ? 'Moved with its title folder' : 'Left as it was');
            $batch->setOutcome($file, $outcome->withReport($report->withDetail(FileReportDetail::text($detail))));
        }
    }

    /** What happened to the title folder, as one sentence each file's report carries, or null for nothing worth saying. */
    private function titleFolderDetail(TitleFolderTemplatePlan $plan, BatchContext $batch): ?string
    {
        if ($plan->state !== TitleFolderTemplateState::Changes) {
            return match ($plan->state) {
                TitleFolderTemplateState::AlreadyNamed, TitleFolderTemplateState::NoTitleFolder, TitleFolderTemplateState::NoFormat => null,
                TitleFolderTemplateState::Managed => 'The title folder keeps its name, because ' . $plan->manager . NameMark::fromStars(' manages this title, so *Rename Title Folders to Match Media Manager* renames its folder.'),
                TitleFolderTemplateState::Kept, TitleFolderTemplateState::Shortened, TitleFolderTemplateState::GivenByOption => 'The title folder keeps its name, which is kept on purpose.',
                TitleFolderTemplateState::NotInLibrary => 'The title folder keeps its name, because the title is not in the library.',
                TitleFolderTemplateState::MatchNotConfirmed => 'The title folder keeps its name, because the title\'s ' . $plan->detail . ' match must be confirmed first.',
                default => 'The title folder keeps its name. ' . $plan->detail,
            };
        }
        if ($this->runOptions->isDryRun()) {
            return $plan->summary(true) . '.';
        }
        foreach ($batch->getTaskRunFiles() as $file) {
            $batch->reconcileItem($file);
        }
        // The run holds every file in the folder while it moves, so a file another run is changing
        // is waited for, and one that stays in work keeps the folder where it is.
        $claimed = $this->claimFolder($plan->titlePath, static fn(): array => MovedAlong::filesBelow($plan->titlePath));
        if ($claimed->isFailure()) {
            return 'The title folder was not renamed. ' . $claimed->getMessage();
        }
        $claim = $claimed->getValue();
        if (!$claim->isHeld()) {
            return 'The title folder keeps its name. ' . TitleFolderFileUse::heldSentence($plan->titlePath, $claim);
        }
        // The folder's move is written down before the folder moves, as each file's is, so a run stopped
        // after the folder moved has Finish Stopped Renames find the files in it, and taken back when the
        // folder stays.
        $records = $plan->renamesTitleFolder();
        if ($records) {
            RenameMoveList::recordFolder($this->getResultRecorder(), $plan->titlePath, $plan->newTitlePath());
        }
        try {
            $moved = $this->titleFolders->move($plan, $this->runOptions->isAskConnectionsToRescan());
        } finally {
            $this->releaseFolder($claim);
        }
        if ($records && !$plan->moved) {
            RenameMoveList::takeBackFolder($this->getResultRecorder(), $plan->titlePath, $plan->newTitlePath());
        }

        return $moved->isFailure()
            ? 'The title folder was not renamed. ' . $moved->getMessage()
            : $plan->summary(false) . '.';
    }

    /** Whether the run renames each title folder too. */
    private function renamesTitleFolders(): bool
    {
        return Cast::toBool($this->taskRunOptions->get(self::OPTION_RENAME_TITLE_FOLDERS, false), false);
    }

    /**
     * Seeds the registry with a template plan of these files, and answers whether it could.
     *
     * @param list<array{media_file_id: int, path: string}> $entries
     */
    private function seedPlan(array $entries): bool
    {
        if (!$this->namesFiles()) {
            return false;
        }
        $entries = $this->withSeriesTypes($entries);
        if ($entries === []) {
            return false;
        }
        $raw = [
            'version'  => 1,
            'mode'     => RenamePlan::MODE_TEMPLATE,
            'template' => $this->template,
            'naming_formats' => $this->namingFormatTemplates,
            'entries'  => $entries,
            // Each video's sidecars take its new name, as the rename dialog's Template mode
            // does. A file the plan renames itself is never moved as a sidecar.
            'rename_sidecars' => true,
        ];
        if ($this->rules !== null) {
            $raw['rules'] = $this->rules;
        }

        $planResult = RenamePlan::fromArray($raw)->log($this->resultHandler, __METHOD__);
        $plan = $planResult->isSuccess() ? $planResult->getValue() : null;
        if (!$plan instanceof RenamePlan) {
            $this->logger->warning('The template plan was rejected.', LogCategory::forClass(self::class));

            return false;
        }

        $entriesByPath = [];
        foreach ($plan->entries() as $entry) {
            $entriesByPath[$entry->path] = $entry;
        }
        $this->taskPlanRegistry->initialize($plan, $entriesByPath);

        return true;
    }

    /**
     * The entries with the type of each file's series, which decides its Naming Format, and without
     * the files of a series whose type is not known, which keep their names. A run with a template of
     * its own needs no type.
     *
     * @param list<array{media_file_id: int, path: string}> $entries
     * @return list<array{media_file_id: int, path: string, series_type?: string}>
     */
    private function withSeriesTypes(array $entries): array
    {
        if ($this->namingFormatTemplates === []) {
            return $entries;
        }
        $typed = [];
        foreach ($entries as $entry) {
            $type = $this->seriesTypeOf($entry['path']);
            if ($type instanceof SonarrSeriesType) {
                $typed[] = [...$entry, 'series_type' => $type->value];
            }
        }

        return $typed;
    }

    /** The type of the series the file belongs to, or the message that says why it is not known. */
    private function seriesTypeOf(string $path): SonarrSeriesType|string
    {
        $titlePath = $this->titleFolders->titlePathOf($path);
        if ($titlePath === '') {
            return SonarrSeriesType::Standard;
        }
        $key = PathNormalizer::onDiskKey($titlePath);
        if (!isset($this->seriesTypes[$key])) {
            $read = $this->seriesTypeReader->of($titlePath)->log($this->resultHandler, __METHOD__);
            $this->seriesTypes[$key] = $read->isSuccess() ? $read->getValue() : $read->getMessage();
        }

        return $this->seriesTypes[$key];
    }

    /**
     * @return Result<ProcessOutcome>
     */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        if (($taskRunFile->getMediaFileId() ?? 0) <= 0) {
            return ItemResult::skippedReason(TaskSkip::of(self::NOT_IN_LIBRARY));
        }
        if ($this->namingFormatTemplates !== []) {
            $type = $this->seriesTypeOf($taskRunFile->getRealPath());
            if (!$type instanceof SonarrSeriesType) {
                return ItemResult::skippedReason(TaskSkip::of(self::SERIES_TYPE_NOT_READ)->withDetail(FileReportDetail::output($type)));
            }
        }

        return $this->renameFiles->processPlanItem(
            $taskRunFile,
            fn(array $along): Result => $this->claimFileForMutation($taskRunFile, $along),
            $this->getResultRecorder(),
            true,
            LogCategory::forClass(self::class),
            $this->presetName,
            $this->ringTurn($taskRunFile),
        );
    }

    /** Whether the run has a template or the Naming Formats to name its files with. */
    private function namesFiles(): bool
    {
        return $this->template !== '' || $this->namingFormatTemplates !== [];
    }

    private function presetId(): int
    {
        $raw = $this->taskRunOptions->get('preset_id', '');
        if (is_int($raw)) {
            return $raw > 0 ? $raw : 0;
        }

        return Cast::toInt($raw, 0);
    }
}
