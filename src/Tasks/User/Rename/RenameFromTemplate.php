<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Config;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\RowReference;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaFileRepository;
use App\Library\Rename\FilenameTemplate;
use App\Library\Rename\TemplateDetailedMediaInfoNeed;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Batch\Contracts\CarriesSidecarsInterface;
use App\Tasks\Batch\Contracts\OrdersFoundFilesInterface;
use App\Tasks\Batch\Contracts\UsesDetailedMediaInfoInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\RenamePlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\User\Manage\RenameFiles;

/**
 * Rebuilds filenames from a Template rename preset or a raw Sonarr-style template.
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
    description  : 'Each filename is rebuilt from a metadata template.',
    changeVerb   : 'renamed',
    icon         : 'fa-pen',
    category     : 'rename',
    defaults     : [
        'skip_processed' => false,
        'preset_id'      => '',
        'template'       => '',
        LongNamesTaskOption::KEY => LongNamesTaskOption::APP_SETTING,
    ],
    optionsSchema: [
        [
            'key'         => 'preset_id',
            'type'        => 'select',
            RowReference::KEY => RowReference::RenamePreset,
            'label'       => 'Template Preset',
            'description' => 'Each file uses this Template rename preset. Leave empty when Filename Template is set.',
            'options'     => [
                ['value' => '', 'label' => 'Choose…'],
            ],
        ],
        [
            'key'         => 'template',
            'type'        => 'text',
            'label'       => 'Filename Template',
            'description' => 'Filenames use this Sonarr-style template when no Template Preset is set, such as {Series Title} - S{season:00}E{episode:00}.',
        ],
        LongNamesTaskOption::FIELD,
    ],
    offersUndo : true,
    mutatesFiles : true,
    hiddenSharedOptions: ['update_version_tag'],
    leavesDiscTreesWhole: true,
)]
class RenameFromTemplate extends AbstractBatchProcessor implements OrdersFoundFilesInterface, CarriesSidecarsInterface, UsesDetailedMediaInfoInterface
{
    #[SkipReason(when: 'The file has no library record, as when no library scan has found it yet, so the template has no title, season, or episode to fill in.', blocked: true)]
    private const string NOT_IN_LIBRARY = 'The file is not in the library';

    private string $template = '';

    /** What the run's template reads that a fast MediaInfo read can get wrong, worked out once a run. */
    private ?DetailedMediaInfoNeed $detailedNeed = null;

    /** The Template Preset's name, or empty for a template typed into the run. */
    private string $presetName = '';

    /** @var array<string, mixed>|null */
    private ?array $rules = null;

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly UiPresetRepository $uiPresetRepository,
        private readonly TaskPlanRegistry $taskPlanRegistry,
        private readonly RenameFiles $renameFiles,
        private readonly MediaFileRepository $mediaFileRepository,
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
        $this->detailedNeed = null;
        $this->presetName = '';
        $this->rules = null;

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
            return Result::invalidArgumentFailure(
                'A Template preset or a filename template is required.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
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
                'That preset is a Rules preset, not a Template preset.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $presetTemplate = trim(Cast::toString($preset->config['template'] ?? ''));
        if ($presetTemplate === '') {
            return Result::invalidArgumentFailure(
                'That Template Preset has no template string.',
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
     * of its own files alone, so the order is settled here, over every file the run found. Files
     * that trade names in a circle are each skipped with the reason. When the database does not
     * answer about a file, the files keep the order they were found in, and each file's own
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

    /**
     * The fields the run's template fills a name from, so a file whose fast read can hide one
     * of them is renamed only once its Detailed MediaInfo is read.
     */
    #[\Override]
    public function detailedMediaInfoNeed(TaskRunFile $taskRunFile): DetailedMediaInfoNeed
    {
        if ($this->template === '') {
            return DetailedMediaInfoNeed::none();
        }

        return $this->detailedNeed ??= TemplateDetailedMediaInfoNeed::of(FilenameTemplate::parse($this->template));
    }

    #[\Override]
    public static function detailedMediaInfoLabelTitle(): string
    {
        return "Waits for a file's Detailed MediaInfo before it renames the file when the template has an audio codec, audio channels, or dynamic range token, because a fast read can get those wrong. A token that names a column, such as the frame rate, waits too.";
    }

    #[\Override]
    public function beforeBatch(BatchContext $batch): void
    {
        $this->taskPlanRegistry->clear();

        $entries = [];
        foreach ($batch->getTaskRunFiles() as $taskRunFile) {
            $mediaFileId = $taskRunFile->getMediaFileId() ?? 0;
            if ($mediaFileId <= 0) {
                continue;
            }
            $entries[] = ['media_file_id' => $mediaFileId, 'path' => $taskRunFile->getRealPath()];
        }

        if ($entries === [] || $this->template === '') {
            $this->logger->debug('beforeBatch: no library files to rename.', LogCategory::forClass(self::class));

            return;
        }

        if ($this->seedPlan($entries)) {
            $this->logger->debug('beforeBatch: seeded template plan for ' . count($entries) . ' file(s).', LogCategory::forClass(self::class));
        }
    }

    /**
     * Seeds the registry with a template plan of these files, and answers whether it could.
     *
     * @param list<array{media_file_id: int, path: string}> $entries
     */
    private function seedPlan(array $entries): bool
    {
        if ($this->template === '') {
            return false;
        }
        $raw = [
            'version'  => 1,
            'mode'     => RenamePlan::MODE_TEMPLATE,
            'template' => $this->template,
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
     * @return Result<ProcessOutcome>
     */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        if (($taskRunFile->getMediaFileId() ?? 0) <= 0) {
            return ItemResult::skippedReason(TaskSkip::of(self::NOT_IN_LIBRARY));
        }

        return $this->renameFiles->processPlanItem(
            $taskRunFile,
            fn(array $along): Result => $this->claimFileForMutation($taskRunFile, $along),
            $this->getResultRecorder(),
            true,
            LogCategory::forClass(self::class),
            $this->presetName,
        );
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
