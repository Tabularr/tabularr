<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Config\LibraryPathSpelling;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\FileExtension;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\OutputRoom;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferOptions;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Access\LibraryPathGuard;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Cleanup\TrashFolder;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\TrashCopyRole;
use App\Library\Paths\TitlePathResolver;
use App\Library\Services\LiveFileRegistrar;
use App\Library\TitleTags\TitleTagPolicyService;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConverterFactory;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNamer;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleFile;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleStaging;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ProvidesOwnFilesInterface;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Plans\UploadSubtitleEntry;
use App\Tasks\Plans\UploadSubtitlesPlan;

/** Installs complete received subtitles beside their matched videos. */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key: '8dd9d4f9',
    label: 'Upload Subtitles',
    writesFiles: true,
    schedulable: Schedulable::NeedsAPlan,
    description: 'Received subtitle files are installed beside their matched videos.',
    changeVerb: 'uploaded',
    icon: 'fa-file-arrow-up',
    category: 'subtitles',
    defaults: [
        'include_extensions' => [],
        // These files arrive complete from the browser before this task installs them.
        'check_file_use' => false,
        'skip_processed' => false,
    ],
    allowDuplicateWhileRunning: true,
    offersUndo: false,
    mutatesFiles: false,
    resolvesStaleTargets: false,
    planClass: UploadSubtitlesPlan::class,
    requiresPlan: true,
    sharedOptions: false,
)]
class UploadSubtitles extends AbstractBatchProcessor implements ProvidesOwnFilesInterface, RunCompletionProcessorInterface
{
    #[SkipReason(when: 'A file holds the name the *Upload* step chose, and its choice for a taken name is *Skip*. The upload is discarded.')]
    private const string NAME_TAKEN = 'A file named {name} exists';

    #[SkipReason(when: 'The name the *Upload* step chose is longer than {setting:library.long_names} allows, and the details name the limit. A name is refused rather than cut, since a cut name would no longer pair with its video.', blocked: true)]
    private const string NAME_TOO_LONG = 'The new name is too long';

    /** @var array<string, UploadSubtitleEntry> */
    private array $installedEntries = [];

    /** @var list<string> */
    private array $installedPaths = [];

    /** @var array<string, FileReport> */
    private array $installedReports = [];

    /** @var array<string, string> The trash path of each replaced file the library did not list, by the key of its path. */
    private array $unlistedReplaced = [];

    /** Why the entry install() last refused was not placed, as its row shows it. */
    private ?ProcessOutcome $lastRefusal = null;

    /**
     * Each provided path's outcomes in the order provided: null for a placed file the run
     * processes, and the row of a file it did not place. Two entries can share a path, as
     * an upload skipped for a name an earlier one of the run took.
     *
     * @var array<string, list<ProcessOutcome|null>>
     */
    private array $settled = [];

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly TaskPlanRegistry $taskPlanRegistry,
        private readonly ReceivedSubtitleStaging $staging,
        private readonly LibraryPathGuard $libraryPathGuard,
        private readonly WritePolicy $writePolicy,
        private readonly TitleTagPolicyService $titleTagPolicies,
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly MediaFileLifecycleRepository $mediaFileLifecycleRepository,
        private readonly TrashFileMover $trashFileMover,
        private readonly FileTransfer $fileTransfer,
        private readonly SubtitleConverterFactory $converterFactory,
        private readonly TaskRunFileFactory $fileFactory,
        private readonly LiveFileRegistrar $registrar,
        private readonly TitlePathResolver $titlePathResolver,
        private readonly LibraryRegistry $libraryRegistry,
        private readonly LibraryChangeBroadcaster $broadcaster,
        private readonly LongNamePolicy $namePolicy,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** @return list<string> */
    #[\Override]
    public function provideFiles(BatchProgressListener $listener, ?FileMutationClaim $claim): array
    {
        $this->installedEntries = [];
        $this->installedPaths = [];
        $this->installedReports = [];
        $this->unlistedReplaced = [];
        $this->settled = [];
        $provided = [];
        $plan = $this->taskPlanRegistry->getPlan();
        if (!$plan instanceof UploadSubtitlesPlan) {
            $this->logger->error('The subtitle upload has no plan.', LogCategory::forClass(self::class));
            return [];
        }

        foreach ($plan->entries() as $entry) {
            $installed = $this->install($entry, $claim);
            if ($installed === null) {
                // The row is the name the upload would have taken, with the file it came from.
                $row = $this->spelledForTheLibrary($entry->targetPath());
                $refusal = $this->lastRefusal ?? ProcessOutcome::failed()->withReport(FileReport::summary('Could not place the subtitle'));
                $report = ($refusal->report ?? FileReport::summary('Could not place the subtitle'))
                    ->withDetail(FileReportDetail::text('Uploaded file: ' . $entry->sourceName));
                $this->settled[PathNormalizer::onDiskKey($row)][] = $refusal->withReport($report);
                $provided[] = $row;
                continue;
            }
            $spelled = $this->spelledForTheLibrary($installed);
            if ($this->registrar->register($spelled, $this->titlePathResolver->getTitlePath($spelled)) === null) {
                $this->logger->warning('Could not register uploaded subtitle ' . $spelled . '.', LogCategory::forClass(self::class));
            }
            $this->installedPaths[] = $spelled;
            $this->installedEntries[PathNormalizer::onDiskKey($spelled)] = $entry;
            $this->settled[PathNormalizer::onDiskKey($spelled)][] = null;
            $provided[] = $spelled;
        }

        return $provided;
    }

    /** The row of an upload the run did not place, or null for a placed file. */
    #[\Override]
    public function settledOutcome(string $path): ?ProcessOutcome
    {
        $key = PathNormalizer::onDiskKey($path);
        if (($this->settled[$key] ?? []) === []) {
            return null;
        }

        return array_shift($this->settled[$key]);
    }

    /** Records why an entry is not placed, as a failure its row shows. */
    private function notPlaced(string $reason): null
    {
        $this->lastRefusal = ProcessOutcome::failed()->withReport(FileReport::summary($reason));

        return null;
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $path = $taskRunFile->getRealPath();
        $entry = $this->installedEntries[PathNormalizer::onDiskKey($path)] ?? null;
        if ($entry === null) {
            return Result::logicFailure("The upload has no entry for this file\n" . LogText::path($path));
        }
        $replaced = $this->unlistedReplaced[PathNormalizer::onDiskKey($path)] ?? null;
        if ($replaced !== null) {
            $taskRunFile->addTrashFile(TrashCopyRole::REPLACED, $replaced, originalPath: $path);
        }

        return Result::successWithObject((new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile($path, OutputKind::AddIndependent))
            ->report($this->installedReports[PathNormalizer::onDiskKey($path)] ?? FileReport::summary('Uploaded'))
            ->build());
    }

    #[\Override]
    public function afterRun(): void
    {
        $plan = $this->taskPlanRegistry->getPlan();
        if ($plan instanceof UploadSubtitlesPlan && $this->installedPaths !== []) {
            $this->broadcaster->afterCopy($this->installedPaths, $plan->askConnections);
        }
    }

    /** Put one staged file beside its video, or report why it stays staged. */
    private function install(UploadSubtitleEntry $entry, ?FileMutationClaim $claim): ?string
    {
        $this->lastRefusal = null;
        $found = $this->staging->find($entry->sessionKey, $entry->receivedId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            $this->logger->error($found->getMessage(), LogCategory::forClass(self::class));
            return $this->notPlaced('The received file is gone');
        }
        $received = $found->getValue();
        if (!$this->sourceMatches($entry, $received)) {
            $this->logger->error('Received subtitle changed since it was reviewed: ' . LogText::name($entry->sourceName), LogCategory::forClass(self::class));
            return $this->notPlaced('The received file changed after the review');
        }
        $videoRead = $this->mediaFileRepository->findMediaFileById($entry->videoId)->log($this->resultHandler, __METHOD__);
        if ($videoRead->isFailure()) {
            return $this->notPlaced('The database did not answer about the video, so the subtitle was not placed');
        }
        $video = $videoRead->getValue();
        if ($video === null || $video['deleted_at'] !== null || $video['file_path'] !== $entry->videoPath
            || !is_file(WindowsLongPath::forPhp($entry->videoPath))) {
            $this->logger->warning('Video changed since the subtitle was reviewed: ' . LogText::path($entry->videoPath), LogCategory::forClass(self::class));
            return $this->notPlaced('The video moved or changed after the upload matched it');
        }
        $folder = dirname($entry->videoPath);
        if (!$this->libraryPathGuard->isWithin($folder, $this->libraryPathGuard->libraryRoots())
            || $this->writePolicy->verdictFor($folder)->isRefused()) {
            $this->logger->warning('Subtitle destination is not writable: ' . LogText::path($folder), LogCategory::forClass(self::class));
            return $this->notPlaced("The video's folder is outside every library or read-only");
        }

        $target = $entry->targetPath();
        if (file_exists(WindowsLongPath::forPhp($target)) && $entry->onConflict === 'skip') {
            $this->logger->notice('Skipped received subtitle because the name is taken: ' . $target, LogCategory::forClass(self::class));
            $this->staging->discard($received);
            $this->lastRefusal = ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NAME_TAKEN, name: basename($target)));
            return null;
        }
        if ($entry->onConflict === 'keep_both') {
            $target = self::keepBothPath($entry);
        }
        $fitted = $this->namePolicy->fit($target, pairedSidecar: true)->log($this->resultHandler, __METHOD__);
        if ($fitted->isFailure()) {
            $this->logger->warning($fitted->getMessage(), LogCategory::forClass(self::class));
            $this->lastRefusal = ProcessOutcome::skipped()->withReport(
                TaskSkip::of(self::NAME_TOO_LONG)->withDetail(FileReportDetail::text($fitted->getMessage())),
            );
            return null;
        }
        if (is_dir(WindowsLongPath::forPhp($target))) {
            $this->logger->warning('A folder has the subtitle name: ' . $target, LogCategory::forClass(self::class));
            return $this->notPlaced("A folder has the subtitle's name");
        }

        $replacing = is_file(WindowsLongPath::forPhp($target));
        // The row of the file it replaces is read before anything moves, because that file goes
        // to the trash and a row left live would list it there.
        $replacedRow = $replacing ? $this->mediaFileRepository->findLiveFileByPath($this->spelledForTheLibrary($target))->log($this->resultHandler, __METHOD__) : null;
        if ($replacedRow?->isFailure() === true) {
            return $this->notPlaced('The database did not answer about the file it replaces, so the subtitle was not placed.');
        }
        $replacedId = RowCast::int($replacedRow?->getValue()['media_file_id'] ?? null);
        if ($replacing) {
            $protection = $this->titleTagPolicies->protectionFromReplacement($this->spelledForTheLibrary($target))->log($this->resultHandler, __METHOD__);
            if ($protection->isFailure()) {
                return $this->notPlaced('Could not read the safety policies');
            }
            $named = $protection->getValue();
            if ($named !== null) {
                $this->logger->notice('Skipped received subtitle because the safety policy "' . LogText::name($named->policyName) . '" protects ' . $target, LogCategory::forClass(self::class));
                $this->staging->discard($received);
                $this->lastRefusal = ProcessOutcome::skippedProtected($named->policyName)->withReport(FileReport::protectedBy($named->policyName));
                return null;
            }
        }
        if ($replacing && $claim === null) {
            $this->logger->error('The subtitle replacement has no file claim: ' . $target, LogCategory::forClass(self::class));
            return $this->notPlaced('Could not claim the file it replaces');
        }
        if ($replacing && $claim !== null) {
            $claimed = $claim->acquire($replacedId, $target, $this->config->settingInt('tasks.file_lock_timeout_seconds'))
                ->log($this->resultHandler, __METHOD__);
            if ($claimed->isFailure()) {
                $this->logger->warning('The subtitle replacement could not claim ' . $target . ': ' . $claimed->getMessage(), LogCategory::forClass(self::class));
                return $this->notPlaced('Could not claim the file it replaces');
            }
        }

        try {
            return $this->installClaimed($entry, $received, $target, $replacing, $replacedId);
        } finally {
            if ($replacing && $claim !== null) {
                $claim->release($replacedId, $target);
            }
        }
    }

    private function sourceMatches(UploadSubtitleEntry $entry, ReceivedSubtitleFile $received): bool
    {
        if ($entry->sourceName !== $received->name || $entry->sourceSize !== $received->size
            || !$this->staging->isComplete($received)) {
            return false;
        }
        $hash = @hash_file('sha256', $this->staging->pathFor($received));

        return is_string($hash) && hash_equals($entry->sourceSha256, $hash);
    }

    private function installClaimed(
        UploadSubtitleEntry $entry,
        ReceivedSubtitleFile $received,
        string $target,
        bool $replacing,
        int $replacedId,
    ): ?string {
        if ($replacing && $entry->onConflict !== 'replace') {
            $this->logger->notice('The subtitle name was taken while uploading: ' . $target, LogCategory::forClass(self::class));
            return $this->notPlaced('Another file took the name during the upload');
        }
        $tempDir = TempDirectoryNames::outputTempDirectoryFor(dirname($target));
        if ($this->fileTransfer->createDirectory($tempDir)->log($this->resultHandler, __METHOD__)->isFailure()) {
            $this->logger->error('Could not create subtitle temp folder: ' . LogText::path($tempDir), LogCategory::forClass(self::class));
            return $this->notPlaced('Could not create a work folder beside the video');
        }
        $sourceExtension = strtolower(FileExtension::of($entry->sourceName));
        // The ASS parser also handles SSA, but the converter names its output by replacing
        // .ass. Give an SSA scratch copy that extension so conversion produces an .srt.
        $scratchExtension = $sourceExtension === 'ssa' && $entry->convertToSrt ? 'ass' : $sourceExtension;
        $tempInput = $tempDir . '/' . TempDirectoryNames::waitingName('received-' . $entry->receivedId, '.' . $scratchExtension);
        $tempOutput = $tempDir . '/' . TempDirectoryNames::waitingName('received-' . $entry->receivedId, '.srt');
        // The copy beside the video, and the SRT file a conversion writes beside it, ask that disk
        // for their room first, as every output asks for its room.
        $staged = $this->staging->pathFor($received);
        $room = $this->fileTransfer->roomToCopyAll($entry->convertToSrt ? [$staged, $staged] : [$staged], $tempInput, OutputRoom::outputOf($target))
            ->log($this->resultHandler, __METHOD__);
        if ($room->isFailure()) {
            return $this->notPlaced($room->getMessage());
        }
        $copied = $this->fileTransfer->copy($staged, $tempInput, TransferOptions::labeled('subtitle-upload'))
            ->log($this->resultHandler, __METHOD__);
        if ($copied->isFailure()) {
            $this->logger->error('Could not stage subtitle beside its video: ' . $copied->getMessage(), LogCategory::forClass(self::class));
            return $this->notPlaced('Could not copy the received file beside the video');
        }

        try {
            $installFrom = $tempInput;
            if ($entry->convertToSrt) {
                $converted = $this->convert($tempInput, $sourceExtension)->log($this->resultHandler, __METHOD__);
                if ($converted->isFailure()) {
                    $this->logger->error('Could not convert received subtitle: ' . $converted->getMessage(), LogCategory::forClass(self::class));
                    return $this->notPlaced('Could not convert the received file to SRT');
                }
                $installFrom = $tempOutput;
            }
            if (!$replacing && file_exists(WindowsLongPath::forPhp($target))) {
                $this->logger->warning('The subtitle name was taken while uploading: ' . $target, LogCategory::forClass(self::class));
                return $this->notPlaced('Another file took the name during the upload');
            }
            $trashPath = null;
            if ($replacing) {
                $resolved = $this->trashFileMover->resolveTarget($target, TrashFolder::of(self::class))->log($this->resultHandler, __METHOD__);
                if ($resolved->isFailure()) {
                    $this->logger->warning('Cannot replace subtitle: ' . $resolved->getMessage(), LogCategory::forClass(self::class));
                    return $this->notPlaced('Could not move the replaced subtitle to the trash');
                }
                $trashPath = $resolved->getValue();
                $moved = $this->trashFileMover->moveToTrash($target, $trashPath)->log($this->resultHandler, __METHOD__);
                if ($moved->isFailure()) {
                    $this->logger->error('Cannot move replaced subtitle to trash: ' . $moved->getMessage(), LogCategory::forClass(self::class));
                    return $this->notPlaced('Could not move the replaced subtitle to the trash');
                }
            }
            $installed = $this->fileTransfer->rename($installFrom, $target)->log($this->resultHandler, __METHOD__);
            if ($installed->isFailure()) {
                if ($trashPath !== null) {
                    $restored = $this->fileTransfer->move($trashPath, $target, TransferOptions::labeled('subtitle-upload-restore'))
                        ->log($this->resultHandler, __METHOD__);
                    if ($restored->isFailure()) {
                        $this->logger->error('The replaced subtitle remains in the trash: ' . LogText::path($trashPath), LogCategory::forClass(self::class));
                    }
                }
                $this->logger->error('Cannot install subtitle: ' . $installed->getMessage(), LogCategory::forClass(self::class));
                return $this->notPlaced('Could not place the subtitle');
            }
            if ($replacedId > 0) {
                $deleted = $this->mediaFileLifecycleRepository->softDeleteFile($replacedId, DbClock::now(), DeleteReason::UPLOAD_REPLACED, $trashPath)->log($this->resultHandler, __METHOD__);
                if ($deleted->isFailure()) {
                    return $this->notPlaced('Could not record the replaced subtitle in the trash');
                }
            } elseif ($trashPath !== null) {
                $this->unlistedReplaced[PathNormalizer::onDiskKey($target)] = $trashPath;
            }
            $this->staging->discard($received);
            // The row names the file, so the report says only what happened to it.
            $report = FileReport::summary('Uploaded');
            if ($replacing) {
                $report = $report->withDetail(FileReportDetail::text('Replaced the file that was there'));
            } elseif (!PathNormalizer::equalsOnDisk($target, $entry->targetPath())) {
                $report = $report->withDetail(FileReportDetail::text('Kept both'));
            }
            $this->installedReports[PathNormalizer::onDiskKey($target)] = $report;

            return $target;
        } finally {
            foreach ([$tempInput, $tempOutput] as $path) {
                if (is_file(WindowsLongPath::forPhp($path))) {
                    @unlink(WindowsLongPath::forPhp($path));
                }
            }
            $this->fileTransfer->removeEmptyWaitingFolder($tempDir);
        }
    }

    /** @return Result<mixed> */
    private function convert(string $input, string $extension): Result
    {
        $pipeline = $extension === 'vtt'
            ? $this->converterFactory->createVttToSrtConverter()
            : $this->converterFactory->createAssToSrtConverter();

        return $pipeline->convertSubtitle($this->fileFactory->createSubtitleFile($input));
    }

    /** Choose a free counter before language and type tags. */
    public static function keepBothPath(UploadSubtitleEntry $entry): string
    {
        $path = $entry->targetPath();
        if (!file_exists(WindowsLongPath::forPhp($path))) {
            return $path;
        }
        $stem = pathinfo($entry->videoPath, PATHINFO_FILENAME);
        for ($counter = 1; $counter < 10000; $counter++) {
            $candidate = dirname($path) . '/' . SubtitleFileNamer::numbered($entry->targetName, $stem, $counter);
            if (!file_exists(WindowsLongPath::forPhp($candidate))) {
                return $candidate;
            }
        }

        return $path;
    }

    private function spelledForTheLibrary(string $path): string
    {
        $canonical = LibraryPathSpelling::canonicalize($this->libraryRegistry->getLibraries(), $path);

        return $canonical === false ? $path : $canonical;
    }
}
