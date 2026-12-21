<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Model\NamingFormat;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\FileTransfer;
use App\Core\Files\FolderListing;
use App\Core\Files\LongNamePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\FilenameTemplate;
use App\Library\Rename\FilenameTemplateEngine;
use App\Library\Rename\NamingFormats;
use App\Library\Rename\SeasonFolderNames;
use App\Library\Rename\TemplateContext;
use App\Library\Rename\TemplateContextSource;
use App\Library\Scanner\SeriesEntryParser;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerSeasonFolderSources;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\CarriesSidecarsInterface;
use App\Tasks\Batch\Contracts\NarrowsFoundFilesInterface;
use App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\NarrowsInBuffers;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\User\Rename\RenameMoveList;

/**
 * Moves an episode that sits loose in its series folder into the folder of its season, with its
 * subtitles and other sidecars, and keeps its file name. An episode is a video or a disc image,
 * an ISO or IMG file, which Sonarr holds as an episode file too.
 *
 * The season comes from the file name, as a library scan reads it, so a file whose name gives no
 * season stays where it is. The folder is the one the series already has for the season, in
 * whatever spelling. Without one, a series Sonarr holds takes the Season Folder Format on the
 * File Naming page, which follows Sonarr's own, and any other series takes the spelling of its
 * other season folders, or that format when it has none. Season 0 goes to `Specials`, as Sonarr
 * and Plex name it. A series that Sonarr keeps without season folders, its Use Season Folders
 * off, stays as it is.
 *
 * Each move is an {@see OutputKind::Move} output that needs an update, so the library rows follow
 * the file and the title's connections are asked to rescan the title once its files are done, as
 * Ask Connections to Rescan says: Sonarr rescans the series and each media server gets a library
 * scan of the series folder, never a metadata refresh. The folders the move adds and leaves get
 * new modified times from the move itself, so Plex reads the subtitles in them again.
 *
 * The batch writes each move down for Undo, and the run writes down the season folders it made, so
 * the Undo on the Tasks page moves each episode and its sidecars back to the series folder, removes
 * a season folder it leaves empty only when this run made it, and asks the connections for the same
 * library scan of the series folder.
 *
 * @return Result<ProcessOutcome>
 */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key          : '1cd7fc9a',
    label        : 'Move Episodes into Season Folders',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Each episode that sits loose in its series folder is moved into the folder of its season, with its subtitles and other sidecars, and keeps its file name. Sonarr names a new season folder for a series it manages.',
    changeVerb   : 'moved',
    icon         : 'fa-folder-tree',
    category     : 'manage',
    defaults     : [
        // A disc image is an episode file to Sonarr, Jellyfin, and Emby, so it moves as a video does.
        'include_extensions' => ['@video', '@disc'],
        'skip_processed'     => false,
    ],
    optionsSchema: [],
    mutatesFiles : true,
    offersUndo   : true,
    hiddenSharedOptions: ['update_version_tag'],
    leavesDiscTreesWhole: true,
    movesFiles   : true,
    connectionKinds: [MediaKind::Series],
)]
class MoveEpisodesIntoSeasonFolders extends AbstractBatchProcessor implements CarriesSidecarsInterface, NarrowsFoundFilesInterface, RecordsMovesForUndoInterface
{
    use NarrowsInBuffers;

    #[SkipReason(when: 'The episode is no longer loose in its series folder, as when it was moved after the run listed it.')]
    private const string NOT_LOOSE = 'The episode is already in a folder inside its series folder';

    #[SkipReason(when: 'The file name gives no season, such as a name with an absolute number or an air date alone, so a season folder could change which episode a library scan reads it as.')]
    private const string NO_SEASON = 'The file name gives no season';

    #[SkipReason(when: 'Use Season Folders is off for the series in Sonarr, which keeps its episodes in the series folder.')]
    private const string MANAGER_KEEPS_ONE_FOLDER = 'Sonarr keeps this series without season folders';

    #[SkipReason(when: 'A file of the same name is already in the season folder. Nothing is overwritten.', blocked: true)]
    private const string NAME_TAKEN = 'A file of the same name is already in the season folder';

    #[SkipReason(when: 'In the season folder, a library scan would read the file as another season or other episodes than its name gives now.')]
    private const string READS_OTHERWISE = 'In the season folder the file would read as another episode';

    /** The folder Sonarr and Plex give season 0. */
    private const string SPECIALS = 'Specials';

    /**
     * Whether Sonarr keeps each series in season folders, by the series folder's on-disk key, read
     * once a run. Per-run state on a memoized singleton, so {@see narrowFoundFiles()}, which every
     * run asks once before its first file, clears it.
     *
     * @var array<string, Result<bool>|null>
     */
    private array $managerAnswers = [];

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly FileTransfer $fileTransfer,
        private readonly TitlePathResolver $titlePathResolver,
        private readonly MediaTypeClassifier $mediaTypeClassifier,
        private readonly SeriesEntryParser $parser,
        private readonly FollowingSidecars $followingSidecars,
        private readonly MediaManagerPathContexts $pathContexts,
        private readonly MediaManagerSeasonFolderSources $seasonFolderSources,
        private readonly NamingFormats $namingFormats,
        private readonly TemplateContextSource $contexts,
        private readonly LongNamePolicy $longNamePolicy,
        private readonly KeptFileRecords $fileRecords,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** One batch per series, so Sonarr is asked about a series once whatever the run's size. */
    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    /**
     * Keeps the files that sit loose in the folder of a series, so a run over a whole library counts
     * only the episodes it may move. A file in a movie or music library, and one already in a folder
     * inside its series folder, is no file of this run.
     */
    #[\Override]
    public function beginNarrowing(): void
    {
        $this->managerAnswers = [];
    }

    #[\Override]
    public function narrowBuffer(array $files): array
    {
        return array_values(array_filter($files, fn(string $path): bool => $this->isLooseEpisode($path)));
    }

    #[\Override]
    public function filesAfterNarrowing(): array
    {
        return [];
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $realPath = PathNormalizer::normalize($taskRunFile->getRealPath());
        if (!$this->isLooseEpisode($realPath)) {
            return ItemResult::skippedReason(TaskSkip::of(self::NOT_LOOSE))->withCategory(LogCategory::forClass(self::class));
        }
        $titlePath = PathNormalizer::normalize($this->titlePathResolver->getTitlePath($realPath));
        $read = $this->parser->parse($realPath, true);
        $season = $read->volumeNumber;
        if ($season === null || $read->entryNumbers === []) {
            return ItemResult::skippedReason(TaskSkip::of(self::NO_SEASON))->withCategory(LogCategory::forClass(self::class));
        }

        $managed = $this->managerAnswer($titlePath);
        if ($managed !== null && $managed->isFailure()) {
            return Result::dependencyFailure('Could not ask Sonarr whether the series uses season folders, so the episode stays where it is')->withCause($managed)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($managed !== null && $managed->isSuccess() && $managed->getValue() !== true) {
            return ItemResult::skippedReason(TaskSkip::of(self::MANAGER_KEEPS_ONE_FOLDER))->withCategory(LogCategory::forClass(self::class));
        }

        $folder = $this->seasonFolderFor($titlePath, $season, $managed !== null && $managed->isSuccess(), $taskRunFile->getMediaFileId() ?? 0);
        if ($folder->isFailure()) {
            return $folder;
        }
        $seasonFolder = PathNormalizer::join($titlePath, $folder->getValue());
        $newPath = PathNormalizer::join($seasonFolder, basename($realPath));
        $after = $this->parser->parse($newPath, true);
        if ($after->volumeNumber !== $season || $after->entryNumbers !== $read->entryNumbers) {
            return ItemResult::skippedReason(TaskSkip::of(self::READS_OTHERWISE))->withCategory(LogCategory::forClass(self::class));
        }
        if (file_exists(WindowsLongPath::forPhp($newPath)) || is_link(WindowsLongPath::forPhp($newPath))) {
            return ItemResult::skippedReason(TaskSkip::of(self::NAME_TAKEN))->withCategory(LogCategory::forClass(self::class));
        }
        // The file keeps its name, so a path the season folder makes too long is refused rather than cut.
        $fits = $this->longNamePolicy->fit($newPath, pairedSidecar: true)->log($this->resultHandler, __METHOD__);
        if ($fits->isFailure()) {
            return Result::fileSystemFailure('The episode would not fit in the season folder')->withCause($fits)->withCategory(LogCategory::forClass(self::class));
        }

        $sidecars = $this->followingSidecars->planAlone($realPath, $newPath);
        $summary = ($this->runOptions->isDryRun() ? 'Would move into ' : 'Moved into ') . basename($seasonFolder);
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()
                ->report(FollowingSidecars::reported(FileReport::summary($summary), 'Sidecars', $sidecars))->build());
        }

        return $this->move($taskRunFile, $realPath, $newPath, $seasonFolder, $sidecars, $summary);
    }

    /**
     * Moves the video and its sidecars into the season folder, making the folder first.
     *
     * @param list<\App\Library\Rename\SidecarMove> $sidecars
     * @return Result<ProcessOutcome>
     */
    private function move(TaskRunFile $taskRunFile, string $realPath, string $newPath, string $seasonFolder, array $sidecars, string $summary): Result
    {
        $options = $this->transferOptions('move-task', $realPath, preserveMtime: true);
        $groupMoves = [[$realPath, $newPath]];
        foreach ($sidecars as $sidecar) {
            if (!$sidecar->isFolder) {
                $groupMoves[] = [$sidecar->oldPath, $sidecar->newPath];
            }
        }
        $readOnly = $this->fileTransfer->readOnlyGroupRefusal($groupMoves, $options);
        if ($readOnly !== null) {
            $this->resultHandler->log($readOnly, __METHOD__);

            return Result::fileSystemFailure('Could not move the episode')->withCause($readOnly);
        }
        $made = $this->fileTransfer->createDirectory($seasonFolder, 'season folder')->log($this->resultHandler, __METHOD__);
        if ($made->isFailure()) {
            return Result::fileSystemFailure("Could not make the season folder\n" . LogText::path($seasonFolder))->withCause($made)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // The move happens from here, so the episode is claimed now with every sidecar that goes with it.
        $claim = $this->claimFileForMutation($taskRunFile, MovedAlong::ofSidecars($sidecars));
        if ($claim->isFailureOrNoOp()) {
            $this->fileTransfer->removeCreatedFolders($made->getValue());

            return $claim;
        }
        // The sidecars are written down before the video moves, so a run stopped in between leaves
        // them for the next run to move rather than in the series folder the video left.
        $owed = $this->followingSidecars->writeDown($realPath, $newPath, $sidecars)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            $this->fileTransfer->removeCreatedFolders($made->getValue());

            return Result::fileSystemFailure('Could not move the episode')->withCause($owed);
        }
        // The moves for Undo, the sidecars' with them, and what Sonarr records for the file, so it has it again
        // at the new path.
        $noted = $this->writeMovesForUndo([$realPath => $newPath], $sidecars)->log($this->resultHandler, __METHOD__);
        $kept = $noted->isFailure() ? $noted : $this->fileRecords->keep([$realPath => $newPath], RenamedFilePlace::Held)->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            $this->followingSidecars->settle($owed->getValue());
            $this->fileTransfer->removeCreatedFolders($made->getValue());

            return Result::fileSystemFailure('Could not move the episode')->withCause($kept);
        }
        try {
            $moved = $this->fileTransfer->move($realPath, $newPath, $options)->log($this->resultHandler, __METHOD__);
            if ($moved->isFailure()) {
                $this->followingSidecars->settle($owed->getValue());
                $this->fileTransfer->removeCreatedFolders($made->getValue());

                return Result::fileSystemFailure('Could not move the episode')->withCause($moved);
            }
            $this->logger->info('Moved ' . LogText::path($realPath) . ' to ' . LogText::path($newPath), LogCategory::forClass(self::class));
            // Undo removes the season folder it leaves empty only when this run made it. The batch
            // writes down the move itself once the outcome returns.
            RenameMoveList::recordMadeFolders($this->getResultRecorder(), $made->getValue());
            $followed = $this->followingSidecars->move($sidecars);
            $this->followingSidecars->followed($owed->getValue());

            return Result::successWithObject((new ProcessOutcomeBuilder())
                ->markChanged()
                ->markNeedsUpdate()
                ->withOutputs([new OutputFile($newPath, OutputKind::Move), ...OutputFile::movedSidecars($followed)])
                ->report(FollowingSidecars::reported(FileReport::summary($summary), 'Sidecars', $followed))
                ->build());
        } finally {
            // A step that threw leaves no row under this worker, which may go on to other jobs.
            $this->followingSidecars->release($owed->getValue());
        }
    }

    /**
     * Whether the file is a video of a series library that sits in its series folder itself, rather
     * than in a folder inside it.
     */
    private function isLooseEpisode(string $path): bool
    {
        $path = PathNormalizer::normalize($path);
        if ($this->mediaTypeClassifier->getMediaKind($path) !== MediaKind::Series) {
            return false;
        }
        $titlePath = $this->titlePathResolver->getTitlePath($path);

        return $titlePath !== '' && PathNormalizer::equalsOnDisk(dirname($path), PathNormalizer::normalize($titlePath));
    }

    /**
     * Whether Sonarr keeps the series in season folders, read once a run for each series, or null
     * when no media manager that has the setting holds the series.
     *
     * @return Result<bool>|null
     */
    private function managerAnswer(string $titlePath): ?Result
    {
        $key = PathNormalizer::onDiskKey($titlePath);
        if (!array_key_exists($key, $this->managerAnswers)) {
            $context = $this->pathContexts->contextFor($titlePath);
            $source = $context === null ? null : $this->seasonFolderSources->forType($context->type);
            $answer = $source?->usesSeasonFolders($titlePath)->log($this->resultHandler, __METHOD__);
            // A media manager that does not hold the series has no say, as one that has no such setting.
            $this->managerAnswers[$key] = $answer === null || $answer->isNoOp() ? null : $answer;
        }

        return $this->managerAnswers[$key];
    }

    /**
     * The name of the folder the season's episodes go in.
     *
     * The folder the series has for the season keeps its name in whatever spelling, because two
     * folders for one season would split it. A season without one takes, for a series Sonarr holds,
     * the Season Folder Format, which follows Sonarr's own, and for any other series the spelling
     * of its other season folders, or the format when it has none. Season 0 is `Specials`.
     *
     * @return Result<string>
     */
    private function seasonFolderFor(string $titlePath, int $season, bool $sonarrHolds, int $mediaFileId): Result
    {
        $onDisk = array_values(array_filter(
            @FolderListing::scan(WindowsLongPath::forPhp($titlePath)) ?: [],
            static fn(string $entry): bool => $entry !== '.' && $entry !== '..'
                && TitlePathResolver::isSeasonFolder($entry) && is_dir(WindowsLongPath::forPhp(PathNormalizer::join($titlePath, $entry))),
        ));
        sort($onDisk, SORT_STRING);
        $names = SeasonFolderNames::of($onDisk);
        if (in_array($names->nameFor($season), $onDisk, true)) {
            return Result::successWithString($names->nameFor($season));
        }
        if ($season === 0) {
            return Result::successWithString(self::SPECIALS);
        }
        if (!$sonarrHolds && $onDisk !== []) {
            return Result::successWithString($names->nameFor($season));
        }

        return $this->formatted($season, $mediaFileId);
    }

    /**
     * The Season Folder Format of the File Naming page for the season, with the series' own values
     * for any other field the format names.
     *
     * @return Result<string>
     */
    private function formatted(int $season, int $mediaFileId): Result
    {
        $format = $this->namingFormats->format(NamingFormat::SeasonFolder);
        $keys = FilenameTemplate::parse($format)->fieldKeys();
        $values = [];
        if ($mediaFileId > 0 && array_diff($keys, ['season']) !== []) {
            $loaded = $this->contexts->load([$mediaFileId], $keys)->log($this->resultHandler, __METHOD__);
            $context = $loaded->isSuccess() ? ($loaded->getValue()[$mediaFileId] ?? null) : null;
            $values = $context === null ? [] : $context->values;
        }
        $render = FilenameTemplateEngine::render($format, TemplateContext::fromArray(['season' => $season] + $values, MediaKind::Series));
        $name = $render->isSkip() ? '' : rtrim(FilenameTemplateEngine::cleanFileName($render->stem ?? ''), ' .');
        if ($name === '' || $name === '.' || $name === '..' || PathNormalizer::holdsASeparator($name)) {
            return Result::invalidArgumentFailure(NameMark::fromStars("The *Season Folder Format* on the *File Naming* page gives no folder name for the season\n")
                . 'Season ' . $season . ($render->isSkip() ? ': ' . ($render->skipReason ?? 'a field it names has no value') : ''))
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($name);
    }
}
