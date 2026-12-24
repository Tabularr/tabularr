<?php

declare(strict_types=1);

namespace App\MediaInfo\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\HeldFileProbe;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ProcessReadBytes;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Progress\NullWorkProgress;
use App\Core\Progress\WorkProgressListener;
use App\Core\ScriptTaskApi;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\InvalidUtf8;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\DetailedMediaInfoMode;
use App\MediaInfo\MediaInfoParseSpeed;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\OptimFrogReader;
use App\MediaInfo\VideoBitrate;
use App\MediaInfo\Worker\MediaInfoReadCommand;
use App\MediaInfo\Worker\MediaInfoReadPace;
use App\MediaInfo\Worker\MediaInfoReadPool;
use App\MediaInfo\Worker\StoppableWorkHold;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Realtime\Mercure\MercurePublisher;

#[ScriptTaskApi('A file\'s stored MediaInfo.')]
class MediaInfoService
{
    /** The most reads one file gets in a run while its folder keeps going silent. */
    private const int MAX_READS_PER_FILE = 3;

    /** The log category of the folder wait after a timed-out read. */
    private const string LOG_CATEGORY = self::class;

    /**
     * The folders this populate run has said it cannot open, or null outside a run. Each warns
     * once a run, and the other files in it are verbose lines.
     *
     * @var array<string, true>|null
     */
    private ?array $reportedFolders = null;

    /**
     * Whether the verdict gate found the file's folder silent during the read now being
     * applied. {@see readAgainIfItsFolderWasSilent()} reads and resets both flags.
     */
    private bool $readMetASilentFolder = false;

    /** Whether {@see readAgainAfterTimeout()} already gave a file its reads on a silent folder. */
    private bool $readsSpentOnASilentFolder = false;

    /**
     * How long a share that went silent keeps an empty answer from it suspect, in seconds. A
     * pool reads ahead of the files this process applies, so an answer read during the
     * silence can arrive after the share answers again.
     */
    private const int SILENT_SHARE_MEMORY_SECONDS = 600;

    /** @var array<string, float> When each share last went silent, by {@see shareOf()}. */
    private array $silentSharesAt = [];

    /**
     * The silent-share budget of the populate run in progress, or null outside one, when a
     * silent folder is waited for with no limit. See {@see withSilentShareBudget()}.
     */
    private ?SilentShareBudget $shares = null;

    /**
     * True while {@see populateForMediaFileIds()} reads the files its caller named as ones to
     * read in detail, and false at every other time, so no other read is detailed by it.
     */
    private bool $readsInDetail = false;

    /**
     * When a child last answered for each file in this populate run, in monotonic seconds. An
     * answer covers one stat of the file, see {@see askBeforeStat()}.
     *
     * @var array<string, float>
     */
    private array $answeredAt = [];

    /**
     * What Automatic has measured about the number of reads at once, kept from one populate to
     * the next, because a scan populates in several calls and each would otherwise start over.
     * It is null while MediaInfo Workers is a number set by hand.
     */
    private ?MediaInfoReadPace $readPace = null;

    /**
     * What Automatic has measured about the number of detailed reads at once, kept apart from
     * {@see $readPace}, because a detailed read asks for more of each file than a fast one and
     * the two would spoil each other's measurements. It is null while MediaInfo Workers is a
     * number set by hand.
     */
    private ?MediaInfoReadPace $detailedReadPace = null;

    /** How many detailed reads at once the last {@see readDetailedFiles()} run allowed. */
    private int $detailedReads = 1;

    /**
     * Whether this populate reads once more a file whose stored verdict is that its reads
     * timed out, as a Scan & Update does. Such a file gets one try, and keeps its verdict
     * when that try times out too.
     */
    private bool $readsTimedOutOnceMore = false;

    /**
     * Told how many files the populate run in progress has checked, after each stat batch of
     * the parallel path, or null outside a run that asked for it. See
     * {@see populateForMediaFileIds()}.
     *
     * @var (\Closure(int): void)|null
     */
    private ?\Closure $onChecked = null;

    /**
     * The records the parallel populate in progress has read and not written yet, with the hook
     * calls that wait for them, or null outside one, when each record is written as it is
     * stored. See {@see MediaInfoWriteBatch}.
     */
    private ?MediaInfoWriteBatch $writeBatch = null;

    /**
     * The files of the parallel populate in progress whose writer of the statistics tags is read
     * once its records are written, by media file id, or null outside one. See
     * {@see readWritersTogether()}.
     *
     * @var array<int, string>|null
     */
    private ?array $writersToRead = null;

    /** The reads of the writers of statistics tags of the run in progress, or null outside one. */
    private ?StatisticsWriterRun $writerRun = null;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly Config              $config,
        private readonly LoggerInterface     $logger,
        private readonly ResultHandler       $resultHandler,
        private readonly MediaInfoRepository $mediainfoRepository,
        private readonly MediaInfoJsonParser $mediainfoJsonParser,
        private readonly CommandRunner         $execCommand,
        private readonly MediaInfoReadPool $mediainfoReadPool,
        private readonly ToolPathResolver $toolPaths,
        private readonly FfprobeFallbackProber $ffprobeFallback,
        private readonly ScanExclusionPolicyFactory $exclusionPolicyFactory,
        private readonly PathAnswerWait $folderWait,
        private readonly HeldFileProbe $heldFiles,
        private readonly MercurePublisher $publisher,
        private readonly StatisticsWriterReader $statisticsWriters,
        private readonly OptimFrogReader $optimFrog = new OptimFrogReader(),
    ) {}

    /**
     * What a task monitor shows about the number of reads at once while MediaInfo Workers is
     * Automatic, such as "measuring with 3 reads at once", or null when the number is set by
     * hand or no run has read in parallel yet.
     */
    public function readPaceNote(): ?string
    {
        return $this->readPace?->note();
    }

    /**
     * The number of reads at once Automatic settled on in the run under way, or null while it
     * still measures, before any run has read in parallel, and when the number is set by hand.
     * A scan's bar prices the files it has left with it.
     */
    public function settledReadsAtOnce(): ?int
    {
        return $this->readPace !== null && $this->readPace->hasSettled() ? $this->readPace->limit() : null;
    }

    /**
     * The pace of a parallel run under Automatic, whose most reads at once is `$ceiling`, or
     * null for a number set by hand. A pace nothing used for
     * {@see SettingsRegistry::MEDIAINFO_READS_AUTO_KEEP_SECONDS} belongs to an earlier run, and
     * this one measures from the start.
     */
    private function readPaceUpTo(int $ceiling): ?MediaInfoReadPace
    {
        return $this->readPace = $this->paceUpTo($this->readPace, $ceiling);
    }

    /**
     * `$pace`, or a new one when it is missing, was made for another ceiling, or belongs to an
     * earlier run, or null while MediaInfo Workers is a number set by hand.
     */
    private function paceUpTo(?MediaInfoReadPace $pace, int $ceiling): ?MediaInfoReadPace
    {
        if (!$this->config->mediaInfoWorkersAreAutomatic()) {
            return null;
        }
        if ($pace === null || $pace->ceiling() !== $ceiling || $pace->isStale($this->monotonicClock->now())) {
            return new MediaInfoReadPace($ceiling, ProcessReadBytes::isAvailable());
        }

        return $pace;
    }

    /**
     * Retrieves typed mediainfo and refreshes stale cache rows using source_mtime/source_size.
     * @param TaskRunFile $taskRunFile
     * @return Result<MediaInfoRecord>
     */
    public function getMediaInfo(TaskRunFile $taskRunFile): Result
    {
        $filePath = $taskRunFile->getRealPath();
        $this->logger->debug('getMediaInfo request for path: ' . LogText::path($filePath), LogCategory::forClass(self::class));
        $mediaFile = $this->mediainfoRepository->findLiveMediaFileByPath($filePath);
        if ($mediaFile === null) {
            return Result::invalidMetadataFailure('No live media_files row found for path: ' . LogText::path($filePath));
        }

        $getResult = $this->getMediaInfoForMediaFile((int) $mediaFile['id'], $filePath)->log($this->resultHandler, __METHOD__);
        if ($getResult->isFailure()) {
            return $getResult;
        }
        $mediainfoRecord = $getResult->getValue();
        if ($mediainfoRecord === null) {
            return Result::invalidMetadataFailure('No MediaInfo record found for: ' . LogText::path($filePath));
        }
        /** @var MediaInfoRecord $mediainfoRecord */
        return Result::successWithObject($mediainfoRecord);
    }

    /**
     * Reads and stores the MediaInfo of a library file whose stored row is missing or was read
     * before the file last changed, at the level a scan reads at, and leaves a row that is up
     * to date as it is.
     *
     * A task makes this same read when it loads the file through {@see getMediaInfo()}.
     * {@see \App\Tasks\Batch\DetailedMediaInfoCheck} asks for it first, so the row it judges is
     * the row the task then acts by.
     *
     * @return Result<mixed> True when a row was written, false when the stored one was up to date.
     */
    public function bringStoredUpToDate(int $mediaFileId, string $filePath): Result
    {
        return $this->refreshIfStale($mediaFileId, $filePath);
    }

    /**
     * Loads tracked mediainfo when the file exists in media_files, otherwise falls back
     * to an in-memory parse for filesystem-only paths (such as trash/temp/manual scopes).
     *
     * @return Result<MediaInfoRecord>
     */
    public function getMediaInfoWithInMemoryFallback(TaskRunFile $taskRunFile): Result
    {
        $filePath = $taskRunFile->getRealPath();
        $this->logger->debug('getMediaInfoWithInMemoryFallback request for path: ' . LogText::path($filePath), LogCategory::forClass(self::class));

        $mediaFile = $this->mediainfoRepository->findLiveMediaFileByPath($filePath);
        if ($mediaFile !== null) {
            $this->logger->debug('Found live media_files row, using tracked MediaInfo path.', LogCategory::forClass(self::class));
            return $this->getMediaInfo($taskRunFile);
        }

        $this->logger->debug('No live media_files row found, falling back to in-memory MediaInfo parse.', LogCategory::forClass(self::class));
        return $this->getMediaInfoForPathInMemory($filePath);
    }

    /**
     * Parses MediaInfo directly from disk without touching media_files/mediainfo_* tables.
     * Intended for temp/transient outputs that should never be persisted.
     * It reads at the detailed level whatever a scan reads at.
     *
     * @return Result<MediaInfoRecord>
     */
    public function getMediaInfoForPathInMemory(string $filePath): Result
    {
        $this->logger->debug('getMediaInfoForPathInMemory request for path: ' . LogText::path($filePath), LogCategory::forClass(self::class));

        $phpPath = WindowsLongPath::forPhp($filePath);
        if (!is_file($phpPath)) {
            return Result::fileNotFoundFailure('File not found for in-memory MediaInfo read: ' . LogText::path($filePath));
        }

        $sourceSize = @filesize($phpPath);
        if ($sourceSize === false) {
            return Result::fileSystemFailure('Unable to read file size for in-memory mediainfo: ' . LogText::path($filePath));
        }

        $sourceMtime = @filemtime($phpPath);
        if ($sourceMtime === false) {
            return Result::fileSystemFailure('Unable to read file mtime for in-memory mediainfo: ' . LogText::path($filePath));
        }

        // Always the detailed read: a task acts on what this returns, such as a delay it expects
        // to be gone from a file it just wrote, and nothing stores the read, so no later check
        // could tell that a fast read had left a field empty.
        $parseSpeed = MediaInfoParseSpeed::detailed();
        $generateResult = $this->generateMediaInfoJson(0, $filePath, $parseSpeed)->log($this->resultHandler, __METHOD__);
        if ($generateResult->isFailure()) {
            return $generateResult;
        }

        // mediainfo opens no file whose name is not UTF-8, so its empty answer says nothing of the file.
        if (InvalidUtf8::isIn($filePath) && $this->reportsNoMediaSection($generateResult->getValue())) {
            $recovered = $this->recoverFromEmptyMediaSection($filePath, 0, (int) $sourceMtime, (int) $sourceSize);
            if ($recovered !== null) {
                return $recovered instanceof Result ? $recovered : Result::successWithObject($recovered);
            }
        }

        $createResult = $this->createMediaInfoRecordFromJson(
            $generateResult->getValue(),
            0,
            (int) $sourceMtime,
            (int) $sourceSize,
        );
        $createResult->log($this->resultHandler, __METHOD__);
        if ($createResult->isFailure()) {
            return $createResult;
        }
        /** @var MediaInfoRecord $record */
        $record = $createResult->getValue();
        $record = $record->withParseSpeed($parseSpeed);

        // Transient and trash paths get the fallback too, with the same benefit and the
        // same narrow trigger. Nothing is written here, so an unreadable file needs no verdict.
        // A task reads the bitrate of what it returns, so it carries the writer of the statistics tags.
        $resolved = $this->resolveRecordWithFallback($record, $filePath, 0, (int) $sourceMtime, (int) $sourceSize);

        return $resolved instanceof Result ? $resolved : Result::successWithObject($this->statisticsWriters->complete($resolved, $filePath));
    }

    /**
     * Populate mediainfo for an explicit list of media_file_ids.
     *
     * @param array<int> $mediaFileIds
     * @param ?callable(int $mediaFileId, string $stage): void $onFilePopulated
     *          Optional per-file hook. $stage is one of:
     *          'before', invoked just before populate begins for this file;
     *          'after', invoked after a successful database write of a refreshed file;
     *          'skipped', when the file was already fresh and nothing was written;
     *          'failed', when populate failed for this file;
     *          'gone', when the file was replaced or removed before it was read.
     *          Every file gets 'before' and then one of the others, including a file decided
     *          while the parallel pool is prepared.
     *          LibraryScanner uses it to emit Mercure row update events.
     *
     * @param array<int> $inDetail The ids among `$mediaFileIds` to read in detail whatever a
     *          scan reads at. A task names the new row of a file it renamed or replaced whose
     *          old row was read in detail, so a file never loses its Detailed MediaInfo to a
     *          task. They are read one at a time, after the other files.
     *
     * @param (\Closure(int): void)|null $onChecked Told how many files the run has checked, by
     *          their size and modified time, after each batch of
     *          {@see SettingsRegistry::MEDIAINFO_STAT_ASK_BATCH} that reads several files at
     *          once checks. A scan says on its line that the files are checked until the
     *          first read ends.
     * @param StatisticsWriterRun|null $writerRun The reads of the writers of statistics tags of the whole
     *          run, which a scan passes to each of its calls, or null for a run of this call alone.
     *
     * @return array{processed:int, skipped:int, refreshed:int, failed:int, gone:int}
     */
    public function populateForMediaFileIds(array $mediaFileIds, ?callable $onFilePopulated = null, ?SilentShareBudget $shares = null, array $inDetail = [], bool $readsTimedOutOnceMore = false, ?\Closure $onChecked = null, ?StatisticsWriterRun $writerRun = null): array
    {
        // De-duplicated up front rather than through getLiveMediaFilesByIds()' own
        // array_unique, which sees a single chunk, so a duplicate id straddling two chunks
        // would be populated twice.
        $ids = array_values(array_unique(array_map('intval', $mediaFileIds)));
        $this->logger->debug('Populating MediaInfo for explicit media_file_ids count=' . count($ids), LogCategory::forClass(self::class));

        $this->readsTimedOutOnceMore = $readsTimedOutOnceMore;
        $this->onChecked = $onChecked;
        try {
            $detailed = array_values(array_intersect($ids, array_map('intval', $inDetail)));
            if ($detailed === []) {
                return $this->withSilentShareBudget($shares, false, fn(): array => $this->populateIdsInChunks($ids, $onFilePopulated), $writerRun);
            }
            $others = array_values(array_diff($ids, $detailed));

            return $this->withSilentShareBudget($shares, false, function () use ($others, $detailed, $onFilePopulated): array {
                $stats = $others === [] ? $this->createPopulationStats() : $this->populateIdsInChunks($others, $onFilePopulated);
                $this->readsInDetail = true;
                try {
                    $read = $this->populateIdsInChunks($detailed, $onFilePopulated);
                } finally {
                    $this->readsInDetail = false;
                }
                foreach ($read as $key => $count) {
                    $stats[$key] += $count;
                }

                return $stats;
            }, $writerRun);
        } finally {
            $this->readsTimedOutOnceMore = false;
            $this->onChecked = null;
        }
    }

    /**
     * Whether the stored MediaInfo of a file comes from a detailed read. A question the database
     * does not answer counts as no, because the only cost is that the background read reads the
     * file once more.
     */
    public function wasReadInDetail(int $mediaFileId): bool
    {
        $found = $this->mediainfoRepository->findGeneralByMediaFileId($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return false;
        }
        $general = $found->getValue();

        return $general instanceof MediaInfoGeneral && $general->parseSpeed === MediaInfoParseSpeed::detailed();
    }

    /**
     * Gives the stored MediaInfo of a file that moved to the file's new row, and says whether it did.
     *
     * A move or a rename changes no byte of the file, so the read the old row holds is the new
     * row's too, as the library scan keeps it for a rename it finds. It follows only while it
     * describes the file at `$newPath`, which is when a populate would read nothing for it. A file
     * that was never read, or whose size or modified time differs, or whose read does not follow a
     * move, see {@see MediaInfoRepository::relinkMediaFileId()}, answers no, and its caller reads it.
     */
    public function followMovedFile(int $oldMediaFileId, int $newMediaFileId, string $newPath): bool
    {
        $stored = $this->mediainfoRepository->findGeneralByMediaFileId($oldMediaFileId)->log($this->resultHandler, __METHOD__);
        $general = $stored->isSuccess() ? $stored->getValue() : null;
        if (!$general instanceof MediaInfoGeneral) {
            return false;
        }
        // A link whose target moves later in the same run has no size yet, which is no fault of the run.
        $stats = $this->readSourceStats($newPath);
        if ($stats->isFailure()) {
            return false;
        }
        [$size, $mtime] = $stats->getValue();
        if (!$this->isCacheFresh($general, $size, $mtime)) {
            return false;
        }

        $relinked = $this->mediainfoRepository->relinkMediaFileId($oldMediaFileId, $newMediaFileId)->log($this->resultHandler, __METHOD__);

        return $relinked->isSuccess() && $relinked->getValue() > 0;
    }

    /**
     * Runs one populate under `$shares`, or under a budget of its own that it reports once the
     * populate is done.
     *
     * No populate waits on a silent share without limit. Each share gets
     * {@see SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS} of silence for the run, and its
     * files are left unread once that is spent. A caller that populates in several calls, such
     * as a scan, passes one budget to all of them and reports it itself. The reads of the writers of
     * statistics tags end together in the same way, for `$writerRun` or for this populate alone.
     *
     * @param \Closure(): array{processed:int, skipped:int, refreshed:int, failed:int, gone:int} $populate
     * @return array{processed:int, skipped:int, refreshed:int, failed:int, gone:int}
     */
    private function withSilentShareBudget(?SilentShareBudget $shares, bool $forced, \Closure $populate, ?StatisticsWriterRun $writerRun = null): array
    {
        $previousRun = $this->writerRun;
        $this->writerRun = $writerRun ?? new StatisticsWriterRun();
        $previous = $this->shares;
        $budget = $shares ?? new SilentShareBudget();
        $this->shares = $budget;
        $this->answeredAt = [];
        try {
            return $populate();
        } finally {
            $this->shares = $previous;
            $this->writerRun = $previousRun;
            $this->answeredAt = [];
            if ($shares === null) {
                $budget->report($this->logger, LogCategory::forClass(self::LOG_CATEGORY), $forced);
            }
        }
    }

    /**
     * The one chunked populate loop. Every population run in the app goes through it: the
     * scan's gap-fill by id, and the library and force paths by scope.
     *
     * Rows are fetched one chunk at a time and released before the next is read. The id
     * list is a packed int list and stays whole. The rows cost about 600 bytes each, so a
     * library-sized run without chunking materializes about 360 MB of candidate rows before
     * the first file is read. See
     * {@see SettingsRegistry::MEDIAINFO_POPULATE_CHUNK_SIZE}.
     *
     * `$ids` must already be de-duplicated.
     * {@see MediaInfoRepository::getLiveMediaFilesByIds()} de-duplicates only what it is
     * handed, so a repeated id straddling two chunks would be populated twice.
     *
     * @param list<int> $ids
     * @param ?callable(int, string): void $onFilePopulated
     * @param ?callable(int, int): void $onProgress Reports against the WHOLE run, not the chunk.
     * @return array{processed:int, skipped:int, refreshed:int, failed:int, gone:int}
     */
    private function populateIdsInChunks(
        array     $ids,
        ?callable $onFilePopulated = null,
        bool      $forceRefresh = false,
        ?callable $onProgress = null,
    ): array {
        $runTotal = count($ids);
        $chunks = array_chunk($ids, SettingsRegistry::MEDIAINFO_POPULATE_CHUNK_SIZE);
        $chunkCount = count($chunks);
        $nextChunk = 0;

        // The chunks are handed out through a producer rather than walked in a loop, so the
        // consumer decides when it wants the next one. The read pool asks the moment a
        // slot frees, which removes the drain-to-empty at every chunk seam: 652 s, 17.9% of
        // pool wall clock, of partial occupancy across one scan's nine batches. A serial run
        // pulls the same way and is unaffected.
        //
        // One chunk of rows stays alive at a time, which is why chunking exists. The pool
        // holds work items for what it has queued, which a top-up bounds at about two
        // chunks' worth, and rows are released as each chunk is prepared.
        //
        // `[]` from this producer means exhausted rather than an empty chunk, so it skips
        // past empty chunks itself rather than making every consumer remember the
        // difference. Rows do vanish between the id query and the fetch, through a delete, a
        // move or a sibling scan, and treating the first such chunk as the end of the run
        // would skip every later chunk, which on a library-sized run is nearly all the work.
        //
        // A row that is gone or excluded from enrichment leaves the run's total, so a run that
        // checks every file it can ends at its total.
        $nextRows = function () use ($chunks, $chunkCount, &$nextChunk, &$runTotal): array {
            while ($nextChunk < $chunkCount) {
                $chunk = $chunks[$nextChunk];
                $nextChunk++;
                if ($chunkCount > 1) {
                    $this->logger->verbose(sprintf(
                        'Populate chunk %d/%s: fetching %s.',
                        $nextChunk,
                        CountFormatter::format($chunkCount),
                        CountFormatter::withNoun(count($chunk), 'candidate row', 'candidate rows'),
                    ), LogCategory::forClass(self::class));
                }

                $rows = $this->dropEnrichmentSuppressed(
                    $this->mediainfoRepository->getLiveMediaFilesByIds($chunk),
                );
                $runTotal -= count($chunk) - count($rows);
                if ($rows !== []) {
                    return $rows;
                }
            }

            return [];
        };

        $rows = $nextRows();
        if ($rows === []) {
            return $this->createPopulationStats();
        }

        // The consumer sees a chunk at a time, so without this a caller's hook restarts at
        // zero on every boundary. Cumulative processed is reported against the run's total.
        $runProgress = $onProgress === null
            ? null
            : static function (int $processed, int $chunkTotal) use ($onProgress, &$runTotal): void {
                $onProgress($processed, $runTotal);
            };

        return $this->populateFromRows($rows, $onFilePopulated, $forceRefresh, $runProgress, $nextRows);
    }

    /**
     * Drops candidate rows a Tier-B rule, meaning index but never enrich, covers.
     *
     * It sits where every populate route in the app converges. The scan's gap-fill by id,
     * the force pass by scope and the per-file refreshes all reach the read pool through
     * {@see populateIdsInChunks()}, so a rule cannot be honored on one route and ignored on
     * another.
     *
     * The gap-fill also filters in SQL, because that query needs the predicate for its
     * candidates to retire; see
     * {@see \App\MediaInfo\Database\MediaInfoRepository::getLiveMediaFileIdsWithoutMediaInfo()}.
     * This guard covers the routes that never ask that question.
     *
     * @param array<int, array{id:int,file_path:string,file_size:int,file_mtime:int}> $rows
     * @return array<int, array{id:int,file_path:string,file_size:int,file_mtime:int}>
     */
    private function dropEnrichmentSuppressed(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }

        $exclusions = $this->exclusionPolicyFactory->current();
        if (!$exclusions->hasEnrichmentRules()) {
            return $rows;
        }

        $kept = [];
        $dropped = 0;
        foreach ($rows as $row) {
            if ($exclusions->suppressesEnrichment($row['file_path'])) {
                $dropped++;
                continue;
            }
            $kept[] = $row;
        }

        if ($dropped > 0) {
            $this->logger->verbose(
                'Skipped ' . CountFormatter::withNoun($dropped, 'file', 'files') . ' excluded from enrichment by library settings.',
                LogCategory::forClass(self::class),
            );
        }

        return $kept;
    }

    /**
     * Reads the stale files under the prefixes, and checks that every other file is current.
     *
     * @param string[] $directoryPrefixes An empty array means all live files.
     * @param WorkProgressListener $progress Told how many files are checked of how many.
     * @param ?callable(int $mediaFileId, string $stage): void $onFilePopulated
     * @return array{processed:int, skipped:int, refreshed:int, failed:int, gone:int}
     */
    public function populateForLibrary(array $directoryPrefixes, ?SilentShareBudget $shares = null, WorkProgressListener $progress = new NullWorkProgress(), ?callable $onFilePopulated = null): array
    {
        return $this->withSilentShareBudget($shares, false, fn(): array => $this->populateForLibraryInternal($directoryPrefixes, false, $progress->advance(...), $onFilePopulated));
    }

    /**
     * Same as populateForLibrary, but it ignores source_mtime and source_size and
     * regenerates every file whatever its freshness. The "Refresh MediaInfo" button in
     * library settings uses it.
     *
     * @param string[] $directoryPrefixes An empty array means all live files.
     * @param WorkProgressListener $progress Told how many files are read of how many, so a
     *        long refresh moves the caller's progress bar.
     * @param SilentShareBudget|null $shares The scan's budget, which holds the roots the scan
     *        found lost, so their files are left unread and keep what they had.
     * @param StatisticsWriterRun|null $writerRun As in {@see populateForMediaFileIds()}.
     * @return array{processed:int, skipped:int, refreshed:int, failed:int, gone:int}
     */
    public function populateForLibraryForceRefresh(array $directoryPrefixes, WorkProgressListener $progress = new NullWorkProgress(), ?SilentShareBudget $shares = null, ?StatisticsWriterRun $writerRun = null): array
    {
        return $this->withSilentShareBudget($shares, true, fn(): array => $this->populateForLibraryInternal($directoryPrefixes, true, $progress->advance(...)), $writerRun);
    }

    /**
     * @param string[] $directoryPrefixes
     * @param ?callable(int $processed, int $total): void $onProgress
     * @param ?callable(int $mediaFileId, string $stage): void $onFilePopulated
     * @return array{processed:int, skipped:int, refreshed:int, failed:int, gone:int}
     */
    private function populateForLibraryInternal(array $directoryPrefixes, bool $forceRefresh, ?callable $onProgress = null, ?callable $onFilePopulated = null): array
    {
        $this->logger->debug('Populating MediaInfo for library scope: ' . ($directoryPrefixes === [] ? 'ALL' : implode(', ', $directoryPrefixes)) . ' force=' . ($forceRefresh ? 'true' : 'false'), LogCategory::forClass(self::class));

        // Ids first, rows per chunk. Fetching the scope as rows makes a force-populate over
        // the whole library hold about 395 MB of candidate rows. The ids are already
        // distinct, at one row per id.
        $ids = $this->mediainfoRepository->getLiveMediaFileIdsInScope($directoryPrefixes);

        return $this->populateIdsInChunks($ids, $onFilePopulated, $forceRefresh, $onProgress);
    }

    /**
     * @param array<int, array{id:int,file_path:string,file_size:int,file_mtime:int}> $rows
     * @param ?callable(int, string): void $onFilePopulated
     * @param ?callable(int, int): void $onProgress Per-file (processed, total) hook.
     * @param ?callable(): array<int, array{id:int,file_path:string,file_size:int,file_mtime:int}> $nextRows
     * @return array{processed:int, skipped:int, refreshed:int, failed:int, gone:int}
     */
    private function populateFromRows(array $rows, ?callable $onFilePopulated = null, bool $forceRefresh = false, ?callable $onProgress = null, ?callable $nextRows = null): array
    {
        $rowCount = count($rows);
        $this->logger->verbose('Population candidate rows: ' . $rowCount, LogCategory::forClass(self::class));
        $workerCount = $this->resolveWorkerCount($rowCount);
        $this->logger->debug(sprintf(
            'Population mode decision rows=%s configured_workers=%d effective_workers=%s',
            CountFormatter::format($rowCount),
            $this->config->getMediaInfoWorkers(),
            CountFormatter::format($workerCount),
        ), LogCategory::forClass(self::class));

        $this->reportedFolders = [];
        try {
            if ($workerCount === 1 || $rowCount <= 1) {
                $this->logger->verbose('Using serial MediaInfo population.', LogCategory::forClass(self::class));
                return $this->populateSerialAcrossChunks($rows, $onFilePopulated, $forceRefresh, $onProgress, $nextRows);
            }

            $this->logger->verbose('Using parallel MediaInfo population with workers=' . $workerCount, LogCategory::forClass(self::class));

            try {
                return $this->populateFromRowsParallel($rows, $workerCount, $onFilePopulated, $forceRefresh, $onProgress, $nextRows);
            } catch (\Throwable $throwable) {
                $this->logger->warning('Parallel population failed, falling back to serial mode: ' . $throwable->getMessage(), LogCategory::forClass(self::class));
                // The producer may be part-consumed, because the parallel attempt can pull
                // chunks before it throws. The serial run continues from wherever it stopped.
                // Rows it already applied are fresh, so re-reading them is the only alternative
                // and it is more work.
                return $this->populateSerialAcrossChunks($rows, $onFilePopulated, $forceRefresh, $onProgress, $nextRows);
            }
        } finally {
            $this->reportedFolders = null;
        }
    }

    /**
     * The serial path over a chunk producer: process the current chunk, then ask for more.
     *
     * A serial run has no idle read slot to protect, so this exists to keep both paths
     * consuming chunks the same way. The producer is the single authority on what is left to
     * do, and a second traversal shape would be a second place for the two to disagree.
     *
     * @param array<int, array{id:int,file_path:string,file_size:int,file_mtime:int}> $rows
     * @param ?callable(int, string): void $onFilePopulated
     * @param ?callable(int, int): void $onProgress
     * @param ?callable(): array<int, array{id:int,file_path:string,file_size:int,file_mtime:int}> $nextRows
     * @return array{processed:int, skipped:int, refreshed:int, failed:int, gone:int}
     */
    private function populateSerialAcrossChunks(array $rows, ?callable $onFilePopulated, bool $forceRefresh, ?callable $onProgress, ?callable $nextRows): array
    {
        $stats = $this->createPopulationStats();
        while ($rows !== []) {
            $completedBefore = $stats['processed'];
            $chunkProgress = $onProgress === null
                ? null
                : static function (int $processed, int $chunkTotal) use ($onProgress, $completedBefore): void {
                    // The hook this is handed reports against the run's total, so only the
                    // numerator is rebased onto what came before.
                    $onProgress($completedBefore + $processed, $chunkTotal);
                };

            foreach ($this->populateFromRowsSerial($rows, $onFilePopulated, $forceRefresh, $chunkProgress) as $key => $value) {
                $stats[$key] += $value;
            }
            unset($rows);

            $rows = $nextRows === null ? [] : $nextRows();
        }

        return $stats;
    }

    /**
     * @param array<int, array{id:int,file_path:string,file_size:int,file_mtime:int}> $rows
     * @param ?callable(int, string): void $onFilePopulated
     * @param ?callable(int, int): void $onProgress
     * @return array{processed:int, skipped:int, refreshed:int, failed:int, gone:int}
     */
    private function populateFromRowsSerial(array $rows, ?callable $onFilePopulated = null, bool $forceRefresh = false, ?callable $onProgress = null): array
    {
        $batchStartedAt = $this->monotonicClock->now();
        $stats = $this->createPopulationStats();
        $total = count($rows);

        foreach ($rows as $row) {
            $mediaFileId = (int) $row['id'];
            if ($onFilePopulated !== null) {
                $onFilePopulated($mediaFileId, 'before');
            }
            $before = $stats;
            $this->applyRowPopulation($stats, $mediaFileId, (string) $row['file_path'], $forceRefresh);
            if ($onFilePopulated !== null) {
                $stage = self::stageOf($before, $stats);
                $onFilePopulated($mediaFileId, $stage);
            }
            if ($onProgress !== null) {
                $onProgress($stats['processed'], $total);
            }
        }

        $this->logPopulationSummary($stats);

        $elapsedSeconds = max(0.001, $this->monotonicClock->now() - $batchStartedAt);
        $throughput = $stats['processed'] / $elapsedSeconds;
        $this->logger->verbose(sprintf(
            'Serial batch timing: elapsed=%.2fs processed=%d throughput=%.2f files/s',
            $elapsedSeconds,
            $stats['processed'],
            $throughput,
        ), LogCategory::forClass(self::class));

        return $stats;
    }

    /**
     * @param array<int, array{id:int,file_path:string,file_size:int,file_mtime:int}> $rows
     * @param ?callable(int, string): void $onFilePopulated
     * @param ?callable(int, int): void $onProgress
     * @return array{processed:int, skipped:int, refreshed:int, failed:int, gone:int}
          * @param ?callable(): array<int, array{id:int,file_path:string,file_size:int,file_mtime:int}> $nextRows
*/
    private function populateFromRowsParallel(array $rows, int $workerCount, ?callable $onFilePopulated = null, bool $forceRefresh = false, ?callable $onProgress = null, ?callable $nextRows = null): array
    {
        $this->writeBatch = new MediaInfoWriteBatch();
        $this->writersToRead = [];
        try {
            $stats = $this->readRowsInParallel($rows, $workerCount, $onFilePopulated, $forceRefresh, $onProgress, $nextRows);
            $this->readWritersTogether($workerCount);

            return $stats;
        } finally {
            $this->writeBatch = null;
            $this->writersToRead = null;
        }
    }

    /**
     * Reads the writers of the statistics tags of the files {@see $writersToRead} holds, as many at
     * once as the run's MediaInfo reads ran, and stores each with the bitrate it gives, once every
     * record of the run is written. One after another beside the MediaInfo reads, 101 such reads
     * made a warm scan of 3,181 files on lab guest 1447 19% slower. A file that got no answer, or
     * whose MediaInfo was written again meanwhile, keeps its figure, and the background runner's
     * StatisticsWriterBackfillDuty reads it later.
     */
    private function readWritersTogether(int $atOnce): void
    {
        $paths = $this->writersToRead ?? [];
        $this->writersToRead = [];
        if ($paths === [] || $this->writerRun?->isOver() === true) {
            return;
        }
        $stored = [];
        foreach ($this->statisticsWriters->readMany($paths, $atOnce, run: $this->writerRun) as $mediaFileId => $read) {
            if ($read->isFailure()) {
                continue;
            }
            $record = $this->mediainfoRepository->findRecordByMediaFileId($mediaFileId)->log($this->resultHandler, __METHOD__);
            $current = $record->isSuccess() ? $record->getValue() : null;
            if (!$current instanceof MediaInfoRecord || !VideoBitrate::needsStatisticsWriter($current)) {
                continue;
            }
            $written = $this->mediainfoRepository->storeStatisticsWriter($current, $read->getValue())->log($this->resultHandler, __METHOD__);
            if ($written->isSuccess() && $written->getValue() === true) {
                $stored[] = $mediaFileId;
            }
        }
        if ($stored !== []) {
            // An open Media page then shows the bitrate each new writer changed.
            $this->announceRead($stored);
        }
        $this->logger->verbose(sprintf(
            'Read the writer of the statistics tags of %s with up to %s ffprobe processes at once, and stored %s.',
            CountFormatter::withNoun(count($paths), 'file', 'files'),
            CountFormatter::format(max(1, $atOnce)),
            CountFormatter::format(count($stored)),
        ), LogCategory::forClass(self::class));
    }

    /**
     * {@see populateFromRowsParallel()} while {@see $writeBatch} holds what its reads found.
     *
     * @param array<int, array{id:int,file_path:string,file_size:int,file_mtime:int}> $rows
     * @param ?callable(int, string): void $onFilePopulated
     * @param ?callable(int, int): void $onProgress
     * @param ?callable(): array<int, array{id:int,file_path:string,file_size:int,file_mtime:int}> $nextRows
     * @return array{processed:int, skipped:int, refreshed:int, failed:int, gone:int}
     */
    private function readRowsInParallel(array $rows, int $workerCount, ?callable $onFilePopulated, bool $forceRefresh, ?callable $onProgress, ?callable $nextRows): array
    {
        $batchStartedAt = $this->monotonicClock->now();
        $total = count($rows);
        $stats = $this->createPopulationStats();
        $expectedPayloadCount = 0;
        $checked = 0;
        // The pool is fed as many checked files as it asks for, a few at a time while its reads
        // run, so the next files are checked while the ones before them are read. Checking a
        // chunk of 5,000 files on a slow share took a minute, in which no read ran and the bar
        // stood still, and checking a batch of 200 took a second of every five in which no new
        // read started. The chunk is the rows of the caller's chunk being checked, and `$offset`
        // is how far the checking has come in it. One chunk of rows is alive at a time.
        $chunk = array_values($rows);
        unset($rows);
        $offset = 0;
        $nextBatch = function (int $most = SettingsRegistry::MEDIAINFO_STAT_ASK_BATCH) use (
            &$chunk,
            &$offset,
            &$stats,
            &$expectedPayloadCount,
            &$total,
            &$checked,
            $nextRows,
            $forceRefresh,
            $onProgress,
            $onFilePopulated,
        ): array {
            while (true) {
                if ($offset >= count($chunk)) {
                    $chunk = $nextRows === null ? [] : array_values($nextRows());
                    $offset = 0;
                    if ($chunk === []) {
                        return [];
                    }
                    $total += count($chunk);
                }
                $batch = array_slice($chunk, $offset, max(1, $most));
                $offset += count($batch);
                $prepared = $this->prepareParallelWorkItems($batch, $forceRefresh, $onFilePopulated);
                foreach ($prepared['stats'] as $key => $value) {
                    $stats[$key] += $value;
                }
                $expectedPayloadCount += count($prepared['workItems']);
                $checked += count($batch);
                if ($this->onChecked !== null) {
                    ($this->onChecked)($checked);
                }
                // Files found fresh never reach the read pool's callback, so they are
                // progress the moment the checking sees them.
                if ($onProgress !== null) {
                    $onProgress($stats['processed'], $total);
                }
                // A batch in which every file was fresh queues nothing, which is not the end of
                // the run, so the checking goes on with the next batch, a whole batch at a time,
                // because no read waits for it and each batch costs one question to the share.
                if ($prepared['workItems'] !== []) {
                    return $prepared['workItems'];
                }
                $most = SettingsRegistry::MEDIAINFO_STAT_ASK_BATCH;
            }
        };
        // The first reads start once the first few files are checked.
        $workItems = $nextBatch(SettingsRegistry::MEDIAINFO_STAT_TOP_UP_FILES);
        $moreToCome = $offset < count($chunk) || $nextRows !== null;

        $this->logger->verbose(sprintf(
            'Parallel preparation of the first batch complete: queued=%s already_fresh=%d prep_failed=%d',
            CountFormatter::format($expectedPayloadCount),
            $stats['skipped'],
            $stats['failed'],
        ), LogCategory::forClass(self::class));

        if ($expectedPayloadCount === 0) {
            $this->writeHeldRecords($stats, $onFilePopulated, true);
            $this->logPopulationSummary($stats);

            $elapsedSeconds = max(0.001, $this->monotonicClock->now() - $batchStartedAt);
            $throughput = $stats['processed'] / $elapsedSeconds;
            $this->logger->verbose(sprintf(
                'Parallel batch timing: workers=%s elapsed=%.2fs processed=%d throughput=%.2f files/s',
                CountFormatter::format($workerCount),
                $elapsedSeconds,
                $stats['processed'],
                $throughput,
            ), LogCategory::forClass(self::class));

            return $stats;
        }

        $processedPayloads = 0;
        $lastApplyHeartbeatAt = $this->monotonicClock->now();
        $lastApplyHeartbeatCount = 0;
        // Files whose own deadline passed in the pool. They are read again once the pool is
        // done, because the wait for a silent folder must not hold the pool's loop.
        $timedOut = [];
        $poolWorkers = self::poolWorkers($workerCount, $expectedPayloadCount, $moreToCome);
        // The pace is made for what the setting allows, not for this run's few files, so a
        // short run does not throw away what a long one measured.
        $readPace = $this->readPaceUpTo(max(1, $this->config->getMediaInfoWorkers()));

        $this->logger->verbose(sprintf(
            'Dispatching %s to %s.',
            CountFormatter::withNoun($expectedPayloadCount, 'stale media file', 'stale media files'),
            CountFormatter::withNoun($poolWorkers, 'concurrent MediaInfo read', 'concurrent MediaInfo reads'),
        ), LogCategory::forClass(self::class));

        // The pool asks for the next batch the moment its queue runs dry, so the checking of
        // each later batch runs while the reads of the one before still run.
        $moreWorkItems = $moreToCome ? $nextBatch : null;

        $genResult = $this->mediainfoReadPool->run(
            $workItems,
            $poolWorkers,
            function (array $readPayloads, int $runningReads) use (&$stats, &$processedPayloads, &$timedOut, &$expectedPayloadCount, &$lastApplyHeartbeatAt, &$lastApplyHeartbeatCount, $onFilePopulated, $forceRefresh, $onProgress, &$total): void {
                // Applying a read stats its file again unless the refresh is forced, so the
                // files are asked in one question first rather than one each.
                if ($this->shares !== null && !$forceRefresh) {
                    $this->askBeforeStat($this->shares, self::refreshedPaths($readPayloads));
                }
                foreach ($readPayloads as $payload) {
                    /** @var array{status: string, mediaFileId: int, filePath: string, error?: string, sourceSize?: int, sourceMtime?: int, mediainfoJson?: string, folderWasSilent?: bool} $payload */
                    if (($payload['status'] ?? '') === MediaInfoReadPool::STATUS_UNREADABLE && $this->shares?->holds($payload['filePath']) !== true) {
                        // The folder is asked now, within its share's budget, so a share that
                        // stopped answering is given up while the pool still has its files to
                        // hand out. A folder that answers is read again after the pool.
                        if ($this->shares !== null) {
                            $payload['folderWasSilent'] = $this->awaitFolderOf($payload['filePath']);
                        }
                        if ($this->shares?->holds($payload['filePath']) !== true) {
                            $timedOut[] = $payload;
                            $processedPayloads++;
                            continue;
                        }
                    }

                    $mediaFileIdForCallback = Cast::toInt($payload['mediaFileId'] ?? 0);
                    if ($onFilePopulated !== null && $mediaFileIdForCallback > 0) {
                        $onFilePopulated($mediaFileIdForCallback, 'before');
                    }
                    $beforeStats = $stats;

                    $this->applyPayloadPopulation($stats, $payload, $forceRefresh)
                        ->log($this->resultHandler, __METHOD__);
                    $processedPayloads++;

                    $this->tellStage($onFilePopulated, $mediaFileIdForCallback, self::stageOf($beforeStats, $stats));
                    if (
                        $processedPayloads === 1
                        || $processedPayloads === $expectedPayloadCount
                        || $processedPayloads % SettingsRegistry::MEDIAINFO_PAYLOAD_PROGRESS_LOG_INTERVAL === 0
                    ) {
                        $this->logger->verbose(sprintf(
                            'Applied payload progress: %d/%s',
                            $processedPayloads,
                            CountFormatter::format($expectedPayloadCount),
                        ), LogCategory::forClass(self::class));
                    }
                }

                $this->writeHeldRecords($stats, $onFilePopulated, false);
                if ($onProgress !== null) {
                    $onProgress($stats['processed'], $total);
                }

                $now = $this->monotonicClock->now();
                if (($now - $lastApplyHeartbeatAt) >= SettingsRegistry::MEDIAINFO_APPLY_HEARTBEAT_INTERVAL_SECONDS) {
                    $elapsedHeartbeatSeconds = max(0.001, $now - $lastApplyHeartbeatAt);
                    $appliedDelta = max(0, $processedPayloads - $lastApplyHeartbeatCount);
                    $applyRate = $appliedDelta / $elapsedHeartbeatSeconds;

                    $this->logger->verbose(sprintf(
                        'Payload apply heartbeat: progress=%d/%s running_reads=%d apply_rate=%.2f items/s refreshed=%d skipped=%d failed=%d',
                        $processedPayloads,
                        CountFormatter::format($expectedPayloadCount),
                        $runningReads,
                        $applyRate,
                        $stats['refreshed'],
                        $stats['skipped'],
                        $stats['failed'],
                    ), LogCategory::forClass(self::class));

                    $lastApplyHeartbeatAt = $now;
                    $lastApplyHeartbeatCount = $processedPayloads;
                }
            },
            $moreWorkItems,
            $this->shares,
            // A read that has run for a patience may be waiting on its share, so the share is
            // asked, within its budget.
            $this->shares === null ? null : function (string $filePath): void {
                if ($this->shares?->holds($filePath) === false) {
                    $this->awaitFolderOf($filePath);
                }
            },
            $readPace,
            // The files a caller named to read in detail are read in detail, and the others at
            // the level the setting gives each read as it starts.
            $this->readsInDetail ? MediaInfoParseSpeed::detailed() : null,
            // Records held for a second are written while the reads that follow them run, even
            // when no read ends meanwhile.
            function () use (&$stats, $onFilePopulated): void {
                $this->writeHeldRecords($stats, $onFilePopulated, false);
            },
        );
        // Everything the pool's reads found is written before the files whose reads timed out
        // are read again, and those few are written one by one, each before its hook is told.
        $this->writeHeldRecords($stats, $onFilePopulated, true);
        $this->writeBatch = null;
        if ($readPace !== null) {
            $this->logger->verbose($readPace->summary(), LogCategory::forClass(self::class));
        }

        foreach ($timedOut as $payload) {
            $this->applyTimedOutPayload($stats, $payload, $onFilePopulated);
            if ($onProgress !== null) {
                $onProgress($stats['processed'], $total);
            }
        }

        if ($genResult->isFailure()) {
            // The pool fails only when it cannot start mediainfo. The files it did not read
            // count as failed, so the run's summary does not read as a complete one.
            $genResult->log($this->resultHandler, __METHOD__);
            $unread = max(0, $total - $stats['processed']);
            $stats['processed'] += $unread;
            $stats['failed'] += $unread;
            $this->logger->warning(sprintf(
                'MediaInfo could not be started, so %s of %s files were not read. They count as failed.',
                CountFormatter::format($unread),
                CountFormatter::format($total),
            ), LogCategory::forClass(self::class));
            $this->logPopulationSummary($stats);

            return $stats;
        }
        $payloadCount = $genResult->getValue();
        /** @var int $payloadCount */

        $this->logger->verbose(sprintf(
            'MediaInfo reads finished. Payload results processed=%s expected=%s',
            CountFormatter::format($payloadCount),
            CountFormatter::format($expectedPayloadCount),
        ), LogCategory::forClass(self::class));

        $this->logPopulationSummary($stats);

        $elapsedSeconds = max(0.001, $this->monotonicClock->now() - $batchStartedAt);
        $throughput = $stats['processed'] / $elapsedSeconds;
        $this->logger->verbose(sprintf(
            'Parallel batch timing: workers=%s elapsed=%.2fs processed=%d throughput=%.2f files/s',
            CountFormatter::format($workerCount),
            $elapsedSeconds,
            $stats['processed'],
            $throughput,
        ), LogCategory::forClass(self::class));

        return $stats;
    }

    /**
     * @param array{processed:int, skipped:int, refreshed:int, failed:int, gone:int} $stats
     */
    private function applyRowPopulation(array &$stats, int $mediaFileId, string $filePath, bool $forceRefresh = false): void
    {
        // One line per failed file. The Result is the whole account, its cause chain folded
        // in, so a second line restating it would be a second Events row for one failure.
        $this->readMetASilentFolder = false;
        $this->readsSpentOnASilentFolder = false;
        if ($this->deferIfHeld($stats, $filePath)) {
            return;
        }
        $refreshResult = $this->refreshIfStale($mediaFileId, $filePath, $forceRefresh);
        if ($refreshResult->isFailure()) {
            $refreshResult = $this->readAgainIfItsFolderWasSilent($mediaFileId, $filePath, $forceRefresh, $refreshResult);
        }
        if ($refreshResult->isFailure() && $this->deferIfHeld($stats, $filePath, $refreshResult)) {
            return;
        }
        $isFailure = $refreshResult->isFailure();
        if ($isFailure && $this->countIfGone($stats, $refreshResult, $filePath)) {
            return;
        }
        $refreshResult->log($this->resultHandler, __METHOD__);
        if ($isFailure) {
            $stats['failed']++;
        }
        // Only a success is unwrapped. A failure carries no refresh flag, and asking one for
        // it trips Result's own warning about getValue() on a failure Result, which fires on
        // every failed populate rather than only under test. The failure is counted above,
        // and a failure is never a refresh, so the outcome is unchanged.
        $wasRefreshed = !$isFailure && $refreshResult->getValue();

        $stats['processed']++;
        if ($wasRefreshed) {
            $stats['refreshed']++;
            $this->logger->verbose('Generated MediaInfo for: ' . LogText::path($filePath), LogCategory::forClass(self::class));
        } else {
            $stats['skipped']++;
        }
    }

    /**
     * Applies a payload whose read timed out in the pool, with the per-file hooks a payload
     * applied in the pool's loop gets.
     *
     * @param array{processed:int, skipped:int, refreshed:int, failed:int, gone:int} $stats
     * @param array{status: string, mediaFileId: int, filePath: string, error?: string, sourceSize?: int, sourceMtime?: int, mediainfoJson?: string, folderWasSilent?: bool} $payload
     * @param ?callable(int, string): void $onFilePopulated
     */
    private function applyTimedOutPayload(array &$stats, array $payload, ?callable $onFilePopulated): void
    {
        $mediaFileId = Cast::toInt($payload['mediaFileId'] ?? 0);
        if ($onFilePopulated !== null && $mediaFileId > 0) {
            $onFilePopulated($mediaFileId, 'before');
        }
        $before = $stats;
        $this->applyPayloadPopulation($stats, $payload)->log($this->resultHandler, __METHOD__);
        if ($onFilePopulated !== null && $mediaFileId > 0) {
            $stage = self::stageOf($before, $stats);
            $onFilePopulated($mediaFileId, $stage);
        }
    }

    /**
     * @param array{processed:int, skipped:int, refreshed:int, failed:int, gone:int} $stats
     * @param array{status: string, mediaFileId: int, filePath: string, error?: string, sourceSize?: int, sourceMtime?: int, mediainfoJson?: string, folderWasSilent?: bool} $payload
     * @return Result<mixed>
     */
    private function applyPayloadPopulation(array &$stats, array $payload, bool $forceRefresh = false): Result
    {
        $status = (string) ($payload['status'] ?? 'failed');
        $mediaFileId = (int) ($payload['mediaFileId'] ?? 0);
        $filePath = (string) ($payload['filePath'] ?? 'unknown');

        $this->logger->debug(sprintf(
            'Applying payload media_file_id=%d status=%s path=%s',
            $mediaFileId,
            $status,
            LogText::path($filePath),
        ), LogCategory::forClass(self::class));

        // Nothing under a share the run stopped waiting on is applied, not even a good read,
        // because applying one stats the file, which waits on that share.
        if ($this->deferIfHeld($stats, $filePath)) {
            return Result::noOp();
        }
        if ($status === MediaInfoReadPool::STATUS_HELD) {
            $stats['processed']++;
            $stats['skipped']++;

            return Result::noOp();
        }

        if ($status === 'failed') {
            $this->readMetASilentFolder = false;
            $this->readsSpentOnASilentFolder = false;
            $readResult = $this->readAgainIfItsFolderWasSilent(
                $mediaFileId,
                $filePath,
                $forceRefresh,
                Result::commandFailure('Failed MediaInfo populate for ' . LogText::path($filePath) . ': ' . (string) ($payload['error'] ?? 'Unknown read error'), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class)),
            );

            return $this->countReadAgain($stats, $readResult, $filePath);
        }

        // The read's own deadline passed, which is the file's doing or its share's. See
        // MediaInfoReadPool and readAgainAfterTimeout().
        if ($status === MediaInfoReadPool::STATUS_UNREADABLE) {
            $readResult = $this->readAgainAfterTimeout(
                $mediaFileId,
                $filePath,
                Cast::toInt($payload['sourceMtime'] ?? 0, 0),
                Cast::toInt($payload['sourceSize'] ?? 0, 0),
                Result::commandFailure((string) ($payload['error'] ?? 'MediaInfo timed out'), LogLevel::Verbose)->withCategory(LogCategory::forClass(self::LOG_CATEGORY)),
                (bool) ($payload['folderWasSilent'] ?? false),
            );
            return $this->countReadAgain($stats, $readResult, $filePath);
        }

        if ($status === 'skipped') {
            $stats['processed']++;
            $stats['skipped']++;
            $this->logger->debug('Skipped unchanged MediaInfo payload for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return Result::noOp();
        }

        if ($status !== 'refreshed') {
            $stats['processed']++;
            $stats['failed']++;
            return Result::invalidMetadataFailure('Unknown MediaInfo payload status: ' . $status);
        }

        /** @var array{mediaFileId: int, filePath: string, sourceSize: int, sourceMtime: int, mediainfoJson: string, parseSpeed?: string} $payload */
        $this->readMetASilentFolder = false;
        $this->readsSpentOnASilentFolder = false;
        if ($this->shareWentSilentRecently($filePath) && $this->reportsNoMediaSection($payload['mediainfoJson'])) {
            // Read during the share's silence, so the answer is the share's, and neither
            // ffprobe's record nor a verdict should stand in for a read.
            $this->logger->notice(sprintf(
                'MediaInfo answered nothing for %s while its share was silent. It is read again now.',
                LogText::path($filePath),
            ), LogCategory::forClass(self::LOG_CATEGORY));
            $readResult = $this->refreshIfStale($mediaFileId, $filePath, $forceRefresh);
            if ($readResult->isFailure()) {
                $readResult = $this->readAgainIfItsFolderWasSilent($mediaFileId, $filePath, $forceRefresh, $readResult);
                if ($this->shares?->holds($filePath) !== true) {
                    $readResult->log($this->resultHandler, __METHOD__);
                }
            }

            return $this->countReadAgain($stats, $readResult, $filePath);
        }
        $refreshResult = $this->refreshGeneratedPayload($payload, $forceRefresh);
        if ($refreshResult->isFailure()) {
            $readResult = $this->readAgainIfItsFolderWasSilent($mediaFileId, $filePath, $forceRefresh, $refreshResult);
            if ($readResult->isFailure() && $this->shares?->holds($filePath) !== true) {
                $readResult->log($this->resultHandler, __METHOD__);
            }

            return $this->countReadAgain($stats, $readResult, $filePath);
        }
        $stats['processed']++;
        if ($refreshResult->isFileInUseNoOp()) {
            $stats['skipped']++;

            return $refreshResult;
        }
        $wasRefreshed = $refreshResult->getValue();
        if ($wasRefreshed) {
            $stats['refreshed']++;
            $this->logger->verbose('Generated MediaInfo for: ' . LogText::path($filePath), LogCategory::forClass(self::class));
            return Result::success();
        }

        $stats['skipped']++;
        return Result::noOp();
    }

    /**
     * Reads a file again when its read failed while its folder did not answer, and returns
     * the failure as it was when the folder answers at once.
     *
     * A Windows SMB client fails every open at once once its server goes silent, after the
     * first one waited, so a read there ends in an empty answer or a missing file rather than
     * in a timeout, measured on a Windows 11 guest. Each failed read asks the file's folder
     * through {@see PathAnswerWait}, as a timed-out one does, and a silent folder is waited
     * for. A folder silent on each of {@see MAX_READS_PER_FILE} reads fails the file for the
     * run with no verdict, so the next scan reads it again.
     *
     * @param Result<mixed> $failure The failed read.
     * @return Result<mixed> True once a row is written, as {@see refreshIfStale()} returns.
     */
    private function readAgainIfItsFolderWasSilent(int $mediaFileId, string $filePath, bool $forceRefresh, Result $failure): Result
    {
        $reads = 1;
        $last = $failure;
        while (true) {
            if ($this->readsSpentOnASilentFolder) {
                $this->readsSpentOnASilentFolder = false;

                return $last;
            }
            $waited = $this->awaitFolderOf($filePath) || $this->readMetASilentFolder;
            $this->readMetASilentFolder = false;
            if (!$waited || $this->shares?->holds($filePath) === true) {
                return $last;
            }
            if ($reads >= self::MAX_READS_PER_FILE) {
                return Result::commandFailure(sprintf(
                    'MediaInfo could not read %s, because its folder stopped answering during each of %d reads. No verdict is stored, so the next scan reads it again.',
                    LogText::path($filePath),
                    $reads,
                ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::LOG_CATEGORY))->withCause($last);
            }

            $last->withLogLevel(LogLevel::Verbose)->log($this->resultHandler, __METHOD__);
            $this->logger->notice(sprintf(
                'MediaInfo could not read %s while its folder did not answer. It is read again now.',
                LogText::path($filePath),
            ), LogCategory::forClass(self::LOG_CATEGORY));
            $reads++;
            $last = $this->refreshIfStale($mediaFileId, $filePath, $forceRefresh);
            if (!$last->isFailure()) {
                return $last;
            }
        }
    }

    /**
     * Waits for the folder holding `$filePath` to answer, remembers its share as silent when
     * it had to, and returns whether it had to.
     *
     * In a populate run the wait spends from the share's budget, and a share whose budget runs
     * out is given up: the wait returns true, and the file and every later one under that share
     * are left unread. A share already given up is not asked again. Outside a run the wait has
     * no limit, as {@see PathAnswerWait} intends.
     */
    private function awaitFolderOf(string $filePath): bool
    {
        $shares = $this->shares;
        if ($shares === null) {
            $waited = $this->folderWait->await([dirname($filePath)], 'MediaInfo read', static function (string $message): void {}, LogCategory::forClass(self::LOG_CATEGORY));
            if ($waited) {
                $this->silentSharesAt[self::shareOf($filePath)] = $this->monotonicClock->now();
            }

            return $waited;
        }
        if ($shares->holds($filePath)) {
            return true;
        }

        return $this->waitWithinBudget($shares, $filePath, dirname($filePath));
    }

    /**
     * Asks `$folder` within what the share of `$filePath` has left, charges its silence to the
     * share, gives the share up once that runs out, and returns whether the folder was silent.
     *
     * A folder that answered late while a read on the same share ended within the time one read
     * may take was not silent, and nothing is charged. Several reads at once can fill a slow
     * link, so the question waits behind them, and on guest 738 on 2026-12-03 a share held to
     * 2 Mbit/s that answered all along was given up after 2 minutes with 14 of 24 films unread.
     * Counting only the reads that ended during the wait itself still gave it up on guest 802,
     * because its two reads ended together every 28 s while each wait lasted 6 to 9 s. A wait
     * with no such read is charged as before, because nothing then says the share still serves
     * its files, so a share that goes silent is charged from one read's time after its last read
     * ended.
     */
    private function waitWithinBudget(SilentShareBudget $shares, string $filePath, string $folder): bool
    {
        $share = $shares->shareOf($filePath);
        // A stat the system held before it failed was already silence, and counts once the
        // share proves silent. A share that answers was not what held it.
        $heldStat = $shares->takeHeldStatSeconds($share);
        $wait = $this->folderWait->silenceWithin(
            [$folder],
            'media info pass',
            $shares->waitingLine(),
            LogCategory::forClass(self::LOG_CATEGORY),
            $shares->remainingSeconds($share),
            $heldStat,
        );
        if ($wait['silentSeconds'] <= 0.0 && $wait['givenUp'] === []) {
            return false;
        }
        if ($wait['givenUp'] === [] && $this->aReadServed($shares, $share)) {
            $shares->waiting('');
            $this->logger->verbose(sprintf(
                '%s answered after %s while reads on it go on ending, so the wait does not count as silence.',
                LogText::path($folder),
                PathAnswerWait::elapsed($wait['silentSeconds']),
            ), LogCategory::forClass(self::LOG_CATEGORY));

            return false;
        }
        $shares->spend($share, $wait['silentSeconds'] + $heldStat);
        $shares->waiting('');
        if ($wait['givenUp'] !== []) {
            $shares->giveUp($share);
        }
        $this->silentSharesAt[self::shareOf($filePath)] = $this->monotonicClock->now();

        return true;
    }

    /**
     * Whether a read on `$share` ended on its own with an answer within the time one read may
     * take.
     */
    private function aReadServed(SilentShareBudget $shares, string $share): bool
    {
        foreach ($this->mediainfoReadPool->servedReadFiles() as $served) {
            if ($shares->shareOf($served) === $share) {
                return true;
            }
        }

        return false;
    }

    /**
     * Asks a child about each file and its folder before this process stats the file, within
     * its share's budget.
     *
     * A stat on a hard NFS mount whose server has gone waits in the kernel with no limit, and no
     * budget can end it there, so the child bears that wait. The child opens each file's folder
     * before it stats the file, because NFS answers a stat from its attribute cache and the
     * open goes to the server. A stat alone answered at once for a file whose attributes were
     * cached with the server already silent, and this process's stat of that file then waited
     * with no limit once they ran out, measured on Debian 13 on 2026-11-11. This process stats
     * the file within {@see SettingsRegistry::MEDIAINFO_STAT_ANSWER_SECONDS} of the answer.
     *
     * A path silent for a patience charges that patience to its share, and the file's folder is
     * waited for within the budget. A share whose budget runs out is given up, and its files
     * are left unread. Windows is not asked, see {@see SilentShareBudget}.
     *
     * @param list<string> $filePaths
     */
    private function askBeforeStat(SilentShareBudget $shares, array $filePaths): void
    {
        if (!$shares->asksBeforeStat()) {
            return;
        }
        /** @var array<string, list<string>> $byShare */
        $byShare = [];
        foreach ($filePaths as $filePath) {
            if (!$shares->holds($filePath)) {
                $byShare[$shares->shareOf($filePath)][] = $filePath;
            }
        }
        foreach ($byShare as $share => $paths) {
            foreach (array_chunk($paths, SettingsRegistry::MEDIAINFO_STAT_ASK_BATCH) as $left) {
                // Each turn spends at least a patience of the share's budget, so the asking ends.
                while ($left !== [] && !$shares->holds($left[0])) {
                    $question = self::folderBeforeFile($left);
                    $silent = $this->folderWait->firstSilent(array_column($question, 0), 'media info pass', LogCategory::forClass(self::LOG_CATEGORY));
                    $now = $this->monotonicClock->now();
                    $answered = count($question) - count($silent);
                    foreach (array_slice($question, 0, $answered) as [$path, $file]) {
                        if ($path === $file) {
                            $this->answeredAt[$file] = $now;
                        }
                    }
                    if ($silent === []) {
                        break;
                    }
                    // The path's patience is silence the folder wait counts, in its lines too.
                    // A folder that answers did not count it, and it is spent here instead.
                    $file = $question[$answered][1];
                    $shares->statHeld($file, SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS);
                    if (!$this->waitWithinBudget($shares, $file, dirname($file))) {
                        $shares->spend((string) $share, SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS);
                        if ($shares->remainingSeconds((string) $share) <= 0.0) {
                            $shares->giveUp((string) $share);
                            break;
                        }
                    }
                    $left = array_values(array_unique(array_column(array_slice($question, $answered), 1)));
                }
            }
        }
    }

    /**
     * How many reads the pool runs at once: those configured, or fewer when no chunk can
     * follow the files queued. A run fed chunk by chunk keeps every slot, because the pool
     * keeps its count for the run, and a first chunk with one stale file would otherwise read
     * every later chunk one file at a time.
     */
    private static function poolWorkers(int $workerCount, int $queued, bool $moreToCome): int
    {
        return $moreToCome ? $workerCount : min($workerCount, $queued);
    }

    /**
     * The question {@see askBeforeStat()} puts to the child: each folder once, before the first
     * of `$filePaths` in it, and then the file. Each path comes with the file it is asked for.
     *
     * @param list<string> $filePaths
     * @return list<array{0: string, 1: string}>
     */
    private static function folderBeforeFile(array $filePaths): array
    {
        $question = [];
        $folders = [];
        foreach ($filePaths as $filePath) {
            $folder = dirname($filePath);
            if (!isset($folders[$folder])) {
                $folders[$folder] = true;
                $question[] = [$folder, $filePath];
            }
            $question[] = [$filePath, $filePath];
        }

        return $question;
    }

    /**
     * Whether this process may stat `$filePath` in this run: asked through {@see askBeforeStat()}
     * unless a child answered for it within {@see SettingsRegistry::MEDIAINFO_STAT_ANSWER_SECONDS},
     * and not under a share the run stopped waiting on. An answer covers one stat.
     */
    private function answersBeforeStat(SilentShareBudget $shares, string $filePath): bool
    {
        $answeredAt = $this->answeredAt[$filePath] ?? null;
        unset($this->answeredAt[$filePath]);
        if ($answeredAt === null || $this->monotonicClock->now() - $answeredAt > SettingsRegistry::MEDIAINFO_STAT_ANSWER_SECONDS) {
            $this->askBeforeStat($shares, [$filePath]);
        }

        return !$shares->holds($filePath);
    }

    /**
     * The files of the reads among `$payloads` that applying stats again.
     *
     * @param array<mixed> $payloads
     * @return list<string>
     */
    private static function refreshedPaths(array $payloads): array
    {
        $paths = [];
        foreach ($payloads as $payload) {
            if (is_array($payload) && ($payload['status'] ?? '') === 'refreshed') {
                $paths[] = Cast::toString($payload['filePath'] ?? '');
            }
        }

        return $paths;
    }

    /**
     * Counts a file under a share the run stopped waiting on as left unread, and returns
     * whether it was one. A read that failed there failed for the share, so its failure is kept
     * at verbose and not counted, and nothing is written for the file. The next scan's gap fill
     * reads it again.
     *
     * @param array{processed:int, skipped:int, refreshed:int, failed:int, gone:int} $stats
     * @param Result<mixed>|null $failure
     */
    private function deferIfHeld(array &$stats, string $filePath, ?Result $failure = null): bool
    {
        if ($this->shares === null || !$this->shares->holds($filePath)) {
            return false;
        }
        $this->shares->defer($filePath);
        $stats['processed']++;
        $stats['skipped']++;
        if ($failure !== null) {
            $failure->withLogLevel(LogLevel::Verbose)->log($this->resultHandler, __METHOD__);
        }

        return true;
    }

    /** Whether the share holding `$filePath` went silent within {@see SILENT_SHARE_MEMORY_SECONDS}. */
    private function shareWentSilentRecently(string $filePath): bool
    {
        $at = $this->silentSharesAt[self::shareOf($filePath)] ?? null;

        return $at !== null && $this->monotonicClock->now() - $at < self::SILENT_SHARE_MEMORY_SECONDS;
    }

    /**
     * The share a path is on: `//server/share` for a UNC path, whose every folder goes silent
     * with its server, and the path's own folder for anything else.
     */
    private static function shareOf(string $filePath): string
    {
        $unix = PathNormalizer::toUnix($filePath);

        return preg_match('#^//[^/]+/[^/]+#', $unix, $match) === 1 ? strtolower($match[0]) : dirname($unix);
    }

    /**
     * Counts a read that {@see readAgainIfItsFolderWasSilent()} or {@see readAgainAfterTimeout()}
     * decided, and returns its outcome, with a held file's deferral kept for the caller to log.
     *
     * A failure under a share the run stopped waiting on is left unread rather than counted.
     *
     * @param array{processed:int, skipped:int, refreshed:int, failed:int, gone:int} $stats
     * @param Result<mixed> $readResult
     * @return Result<mixed>
     */
    private function countReadAgain(array &$stats, Result $readResult, string $filePath): Result
    {
        if ($readResult->isFailure() && $this->deferIfHeld($stats, $filePath, $readResult)) {
            return Result::noOp();
        }
        if ($readResult->isFailure() && $this->countIfGone($stats, $readResult, $filePath)) {
            return Result::noOp();
        }
        $stats['processed']++;
        if ($readResult->isFailure()) {
            $stats['failed']++;

            return $readResult;
        }
        $stats[$readResult->getValue() === true ? 'refreshed' : 'skipped']++;

        return $readResult->isFileInUseNoOp() ? $readResult : Result::success();
    }



    /**
     * @param array<int, array{id:int,file_path:string,file_size:int,file_mtime:int}> $rows
     * @param ?callable(int, string): void $onFilePopulated Fired for each file decided here
     *        rather than queued, as the pool fires it for a queued one.
     * @return array{stats:array{processed:int, skipped:int, refreshed:int, failed:int, gone:int}, workItems:array<int, array<string, mixed>>}
     */
    private function prepareParallelWorkItems(array $rows, bool $forceRefresh = false, ?callable $onFilePopulated = null): array
    {
        $stats = $this->createPopulationStats();
        $workItems = [];

        foreach (array_chunk($rows, SettingsRegistry::MEDIAINFO_STAT_ASK_BATCH) as $batch) {
            // One question for the batch, so each stat below has its child's answer.
            if ($this->shares !== null) {
                $this->askBeforeStat($this->shares, array_map(static fn(array $row): string => (string) $row['file_path'], $batch));
            }
            foreach ($batch as $row) {
                $before = $stats;
                $queued = count($workItems);
                $this->prepareParallelWorkItem($row, $stats, $workItems, $forceRefresh);
                // A file decided here never reaches the pool, so its hooks fire here, or the
                // caller's count of files stops short of its total. A file read here again once
                // its folder answered may have its record held, and its stage then waits for it.
                if ($onFilePopulated !== null && count($workItems) === $queued) {
                    $onFilePopulated((int) $row['id'], 'before');
                    $this->tellStage($onFilePopulated, (int) $row['id'], self::stageOf($before, $stats));
                }
            }
        }

        return [
            'stats'     => $stats,
            'workItems' => $workItems,
        ];
    }

    /**
     * Stats one row's file and queues it for the pool unless its media info is fresh.
     *
     * @param array{id:int,file_path:string,file_size:int,file_mtime:int} $row
     * @param array{processed:int, skipped:int, refreshed:int, failed:int, gone:int} $stats
     * @param array<int, array<string, mixed>> $workItems
     */
    private function prepareParallelWorkItem(array $row, array &$stats, array &$workItems, bool $forceRefresh): void
    {
        $mediaFileId = (int) $row['id'];
        $filePath = (string) $row['file_path'];

        try {
            if ($this->deferIfHeld($stats, $filePath)) {
                return;
            }
            // A file that cannot be stat'ed is a failure, so the closing count names it,
            // unless its folder was silent, when it is read here once the folder answers.
            $statResult = $this->readSourceStats($filePath);
            if ($statResult->isFailure()) {
                $this->readMetASilentFolder = false;
                $this->readsSpentOnASilentFolder = false;
                $readResult = $this->readAgainIfItsFolderWasSilent($mediaFileId, $filePath, $forceRefresh, $statResult);
                $this->countReadAgain($stats, $readResult, $filePath)->log($this->resultHandler, __METHOD__);
                return;
            }

            $workItem = $this->buildParallelWorkItemFromRow($mediaFileId, $filePath, $statResult->getValue(), $forceRefresh);
            if ($workItem === null) {
                $stats['processed']++;
                $stats['skipped']++;
                return;
            }

            $workItems[] = $workItem;
        } catch (\Throwable $throwable) {
            $stats['failed']++;
            $this->logger->warning('Failed MediaInfo populate for ' . LogText::path($filePath) . ': ' . $throwable->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * @param array{int, int} $sourceStats The file's size and modification time.
     * @return array<string, mixed>|null
     */
    private function buildParallelWorkItemFromRow(int $mediaFileId, string $filePath, array $sourceStats, bool $forceRefresh = false): ?array
    {
        [$sourceSize, $sourceMtime] = $sourceStats;

        $findResult = $this->mediainfoRepository->findGeneralByMediaFileId($mediaFileId)
            ->log($this->resultHandler, __METHOD__);
        if ($findResult->isFailure()) {
            return null;
        }
        $general = $findResult->getValue();

        if ($general === null) {
            $this->logger->debug(sprintf(
                'MediaInfo cache miss for media_file_id=%d, no mediainfo_general_tracks row found.',
                $mediaFileId,
            ), LogCategory::forClass(self::class));
        } else {
            $cachedSize = $general->sourceSize;
            $cachedMtime = $general->sourceMtime;
            if ($cachedSize !== $sourceSize || $cachedMtime !== $sourceMtime) {
                $this->logger->debug(sprintf(
                    'MediaInfo cache stale for media_file_id=%d: cached_mtime=%d current_mtime=%d cached_size=%d current_size=%d',
                    $mediaFileId,
                    $cachedMtime,
                    $sourceMtime,
                    $cachedSize,
                    $sourceSize,
                ), LogCategory::forClass(self::class));
            }
        }

        if (!$forceRefresh && $this->isCacheFresh($general, $sourceSize, $sourceMtime)) {
            $this->logger->debug('MediaInfo cache fresh for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return null;
        }
        if ($this->heldFiles->isHeldWithoutReadSharing($filePath)) {
            self::heldFileDeferral($filePath)->log($this->resultHandler, __METHOD__);
            return null;
        }

        $this->logger->verbose(sprintf(
            '%s MediaInfo generation for media_file_id=%d source_mtime=%d source_size=%dB',
            $forceRefresh ? 'Force-queuing' : 'Queuing',
            $mediaFileId,
            $sourceMtime,
            $sourceSize,
        ), LogCategory::forClass(self::class));

        return [
            'mediaFileId' => $mediaFileId,
            'filePath'    => $filePath,
            'sourceSize'  => $sourceSize,
            'sourceMtime' => $sourceMtime,
        ];
    }

    /**
     * @param array{mediaFileId: int, filePath: string, sourceSize: int, sourceMtime: int, mediainfoJson: string, parseSpeed?: string} $payload
     *
     * @return Result<mixed>
     */
    private function refreshGeneratedPayload(array $payload, bool $forceRefresh = false): Result
    {
        $mediaFileId = (int) ($payload['mediaFileId'] ?? 0);
        $filePath = (string) ($payload['filePath'] ?? '');
        $sourceSize = (int) ($payload['sourceSize'] ?? 0);
        $sourceMtime = (int) ($payload['sourceMtime'] ?? 0);
        $mediainfoJson = (string) ($payload['mediainfoJson'] ?? '');

        // A race guard: the file is re-stat'ed in case it changed between the pool
        // capturing the stats and the parent applying the payload. Skipped during a force
        // refresh, because the files are not being modified and the mediainfo_hash
        // comparison catches drift on the next refresh.
        if (!$forceRefresh) {
            $readResult = $this->readSourceStats($filePath);
            if ($readResult->isFailure()) {
                return $readResult;
            }
            [$currentSize, $currentMtime] = $readResult->getValue();

            if ($currentSize !== $sourceSize || $currentMtime !== $sourceMtime) {
                $this->logger->warning('Source changed while awaiting write, regenerating serially for: ' . LogText::path($filePath), LogCategory::forClass(self::class));

                return $this->refreshIfStale($mediaFileId, $filePath);
            }
        }

        $parseSpeed = MediaInfoParseSpeed::tryFrom((string) ($payload['parseSpeed'] ?? ''));

        return $this->persistFromJson($mediainfoJson, $mediaFileId, $filePath, $sourceMtime, $sourceSize, $parseSpeed);
    }

    /**
     * Whether a mediainfo answer is well formed and has no media section, meaning the tool
     * ran, exited 0 and reported nothing.
     *
     * Unparseable output is a different failure, a broken run rather than an unreadable
     * file, and keeps its own error, because sending it to ffprobe would spend about 43 ms
     * on every one.
     */
    private function reportsNoMediaSection(string $mediainfoJson): bool
    {
        $decoded = Json::decodeValue($mediainfoJson, $jsonError, true, 512, JSON_BIGINT_AS_STRING);
        if ($jsonError !== null) {
            $this->logger->debug('Unparseable MediaInfo output: ' . $jsonError, LogCategory::forClass(self::class));
            return false;
        }

        return is_array($decoded) && !is_array($decoded['media'] ?? null);
    }

    /**
     * The ffprobe answer for a file mediainfo returned no media section for, or null when
     * ffprobe cannot read it either. A read a task's time limit ended says nothing about the file,
     * so its failure is the answer.
     *
     * @return MediaInfoRecord|Result<never>|null
     */
    private function recoverFromEmptyMediaSection(
        string $filePath,
        int $mediaFileId,
        int $sourceMtime,
        int $sourceSize,
    ): MediaInfoRecord|Result|null {
        if ($filePath === '') {
            return null;
        }
        $header = $this->fromHeader($filePath, $mediaFileId, $sourceMtime, $sourceSize);
        if ($header !== null) {
            return $header;
        }

        $probeResult = $this->ffprobeFallback->probe($filePath, $mediaFileId, $sourceMtime, $sourceSize)
            ->log($this->resultHandler, __METHOD__);
        if ($probeResult->isFailure()) {
            return WorkStops::in($probeResult) === null ? null : $probeResult;
        }

        $this->logger->warning(sprintf(
            'MediaInfo read nothing from %s (media_file_id=%d); ffprobe supplied the record instead.',
            LogText::path($filePath),
            $mediaFileId,
        ), LogCategory::forClass(self::class));

        /** @var MediaInfoRecord $recovered */
        $recovered = $probeResult->getValue();

        return $recovered;
    }

    /**
     * Whether the cached mediainfo for a file can be reused as it stands.
     *
     * One half is the stat comparison: the same size and the same mtime means nothing to
     * do. That test alone is wrong for a row that describes nothing.
     *
     * A failed probe writes a row too. mediainfo answers, the row records its version and
     * no usable field, with no format, no duration and no streams, and its `source_size`
     * and `source_mtime` match the file, because the file is fine and mediainfo could not
     * read it. The stat test then says fresh forever. On a large library that leaves
     * 365 files permanently undescribed, 319 of them MP3s carrying ID3v2 tags up to
     * 17.8 MB, which mediainfo will not parse past, reproduced on MediaInfoLib v23.11,
     * v25.04 and v26.01, so it is neither a version gap nor a timeout.
     * `getLiveMediaFileIdsWithoutMediaInfo()` re-queues those files, and without this test
     * they arrive here and are skipped again, so the queue has no effect. A row that exists
     * is not a row with data.
     *
     * An unusable row is therefore stale, and re-probing it gives the ffprobe fallback in
     * {@see resolveRecordWithFallback()} something to fall back from.
     *
     * The exception is a row already marked unreadable by every prober; see
     * {@see MediaInfoGeneral::UNREADABLE_MISC_KEY}. mediainfo read nothing and ffprobe
     * refused the file, so it is not media. That verdict is fresh and expires the ordinary
     * way, when the file's own stats change.
     *
     * Ordering matters for cost. The stat test is free and rejects almost everything, the
     * counter test is free and rejects the rest, and only a row that already looks empty
     * pays for the four `EXISTS` probes. That is the short-circuit
     * {@see MediaInfoRepository::UNUSABLE_MEDIAINFO_ROW} relies on, for the same reason.
     */
    private function isCacheFresh(?MediaInfoGeneral $general, int $sourceSize, int $sourceMtime): bool
    {
        if ($general === null || $general->sourceSize !== $sourceSize || $general->sourceMtime !== $sourceMtime) {
            return false;
        }

        if (!$general->describesNoContent()) {
            return true;
        }
        if ($general->hasUnreadableMarker()) {
            // The verdict of reads that timed out is asked about once more by a Scan & Update.
            return !($this->readsTimedOutOnceMore && $general->readsTimedOut());
        }

        return $this->mediainfoRepository->hasAnyTrackOrMusicRow($general->mediaFileId);
    }

    /**
     * The hook stage for one file, from the stats before and after it was decided.
     *
     * @param array{processed:int, skipped:int, refreshed:int, failed:int, gone:int} $before
     * @param array{processed:int, skipped:int, refreshed:int, failed:int, gone:int} $after
     */
    private static function stageOf(array $before, array $after): string
    {
        return match (true) {
            $after['gone'] > $before['gone']           => 'gone',
            $after['failed'] > $before['failed']       => 'failed',
            $after['refreshed'] > $before['refreshed'] => 'after',
            default                                    => 'skipped',
        };
    }

    /**
     * Counts a failed read as gone when its file no longer exists and its folder answers, and
     * returns whether it did.
     *
     * Sonarr, Radarr and Lidarr replace a file by importing its upgrade and deleting the old
     * one, and a long scan reaches some files after that. Such a file is not a failure, because
     * nothing about it can be read and the next walk of its folder indexes what replaced it.
     * A file whose folder is gone too stays a failure, because an unmounted share looks the same,
     * and so does one under a folder this account cannot open, which is there all the same.
     *
     * @param array{processed:int, skipped:int, refreshed:int, failed:int, gone:int} $stats
     * @param Result<mixed> $failure
     */
    private function countIfGone(array &$stats, Result $failure, string $filePath): bool
    {
        $phpPath = WindowsLongPath::forPhp($filePath);
        clearstatcache(true, $phpPath);
        if (file_exists($phpPath) || !is_dir(WindowsLongPath::forPhp(dirname($filePath)))
            || PathReachability::blockingFolder($filePath) !== null) {
            return false;
        }
        $failure->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
        $this->logger->info(
            LogText::path($filePath) . ' was replaced or removed before its media info was read.',
            LogCategory::forClass(self::LOG_CATEGORY),
        );
        // Skipped counts every file that was not refreshed, as it does for a failure.
        $stats['processed']++;
        $stats['skipped']++;
        $stats['gone']++;

        return true;
    }

    /**
     * @param string $filePath
     * @return Result<array{int, int}>
     */
    private function readSourceStats(string $filePath): Result
    {
        if ($this->shares !== null && !$this->answersBeforeStat($this->shares, $filePath)) {
            return Result::fileSystemFailure(
                'MediaInfo did not read ' . LogText::path($filePath) . ', because its share stopped answering during the media info pass.',
                LogLevel::Verbose,
            )->withCategory(LogCategory::forClass(self::LOG_CATEGORY));
        }
        $phpPath = WindowsLongPath::forPhp($filePath);
        $statStartedAt = $this->monotonicClock->now();
        if (!is_file($phpPath)) {
            $folder = PathReachability::blockingFolder($filePath);
            $this->shares?->statHeld($filePath, $this->monotonicClock->now() - $statStartedAt);

            return $folder === null
                ? Result::fileNotFoundFailure('File does not exist: ' . LogText::path($filePath))
                : $this->unopenableFolderFailure($filePath, $folder);
        }

        $sourceSize = @filesize($phpPath);
        $sourceMtime = @filemtime($phpPath);
        if ($sourceSize === false || $sourceMtime === false) {
            return Result::fileNotFoundFailure('Failed to read file stat for: ' . LogText::path($filePath));
        }

        /** @var array{int, int} $tuple */
        $tuple = [(int) $sourceSize, (int) $sourceMtime];
        /** @var Result<array{int, int}> $result */
        $result = Result::successWithArray($tuple);
        return $result;
    }

    /**
     * The failure for a file under a folder this account cannot open. The first file of a
     * folder in a populate run warns and names the folder, and the rest are verbose lines.
     *
     * @return Result<never>
     */
    private function unopenableFolderFailure(string $filePath, string $folder): Result
    {
        $reported = $this->reportedFolders !== null && isset($this->reportedFolders[$folder]);
        if ($this->reportedFolders !== null) {
            $this->reportedFolders[$folder] = true;
        }

        if ($reported) {
            return Result::fileSystemFailure(
                'MediaInfo cannot read ' . LogText::path($filePath) . ', because this account is not allowed to open ' . LogText::path($folder) . '.',
                LogLevel::Verbose,
            )->withCategory(LogCategory::forClass(self::LOG_CATEGORY));
        }

        return Result::fileSystemFailure(sprintf(
            'MediaInfo cannot read the files in %s, because this account is not allowed to open that folder. '
            . 'Check its ownership and permissions, and which account Tabularr runs as. The first is %s.',
            LogText::path($folder),
            LogText::path($filePath),
        ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::LOG_CATEGORY));
    }

    /**
     * @return array{processed:int, skipped:int, refreshed:int, failed:int, gone:int}
     */
    private function createPopulationStats(): array
    {
        return ['processed' => 0, 'skipped' => 0, 'refreshed' => 0, 'failed' => 0, 'gone' => 0];
    }

    /**
     * @param array{processed:int, skipped:int, refreshed:int, failed:int, gone:int} $stats
     */
    private function logPopulationSummary(array $stats): void
    {
        $this->logger->verbose(sprintf(
            'Population summary: processed=%d refreshed=%d skipped=%d failed=%d gone=%d',
            $stats['processed'],
            $stats['refreshed'],
            $stats['skipped'],
            $stats['failed'],
            $stats['gone'],
        ), LogCategory::forClass(self::class));
    }

    private function resolveWorkerCount(int $rowCount): int
    {
        if ($rowCount <= 1) {
            return 1;
        }

        $configured = max(1, $this->config->getMediaInfoWorkers());

        return min($configured, $rowCount);
    }

    /**
     * @param int $mediaFileId
     * @param string $filePath
     * @return Result<MediaInfoRecord>
     */
    private function getMediaInfoForMediaFile(int $mediaFileId, string $filePath): Result
    {
        $this->logger->debug('Loading MediaInfo record for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));

        $refreshResult = $this->refreshIfStale($mediaFileId, $filePath)->log($this->resultHandler, __METHOD__);
        if ($refreshResult->isFailure()) {
            return $refreshResult;
        }
        // A task asked for this file, so the deferral a scan writes at verbose is its failure.
        if ($refreshResult->isFileInUseNoOp()) {
            return Result::fileSystemFailure(sprintf(
                'MediaInfo cannot read %s, because another program has it open without sharing reads.',
                LogText::path($filePath),
            ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $fetchRecordResult = $this->mediainfoRepository->findRecordByMediaFileId($mediaFileId);
        $fetchRecordResult->log($this->resultHandler, __METHOD__);
        if ($fetchRecordResult->isFailure()) {
            return $fetchRecordResult;
        }
        $record = $fetchRecordResult->getValue();

        if ($record === null || $record->general === null) {
            return Result::invalidMetadataFailure('Unable to load MediaInfo after refresh for: ' . LogText::path($filePath));
        }

        $this->logger->debug('Returning MediaInfo record for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));

        return Result::successWithObject($record);
    }

    /**
     * Reads the file with mediainfo unless its stored row is still fresh, and persists what
     * the read found. A file mediainfo cannot read leaves a verdict row rather than nothing;
     * see {@see recordUnreadable()}. A file another program holds is not read; see
     * {@see heldFileDeferral()}.
     *
     * A failure is returned unlogged, so the caller logs it once, as one line.
     *
     * @return Result<mixed> True when a row was written, false when the stored one was fresh.
     */
    private function refreshIfStale(int $mediaFileId, string $filePath, bool $forceRefresh = false): Result
    {
        $readResult = $this->readSourceStats($filePath);
        if ($readResult->isFailure()) {
            return $readResult;
        }
        [$sourceSize, $sourceMtime] = $readResult->getValue();

        $findResult = $this->mediainfoRepository->findGeneralByMediaFileId($mediaFileId);
        if ($findResult->isFailure()) {
            return $findResult;
        }
        $general = $findResult->getValue();

        if ($general === null) {
            $this->logger->debug(sprintf(
                'MediaInfo cache miss for media_file_id=%d, no mediainfo_general_tracks row found.',
                $mediaFileId,
            ), LogCategory::forClass(self::class));
        } else {
            $cachedSize = $general->sourceSize;
            $cachedMtime = $general->sourceMtime;
            if ($cachedSize !== $sourceSize || $cachedMtime !== $sourceMtime) {
                $this->logger->debug(sprintf(
                    'MediaInfo cache stale for media_file_id=%d: cached_mtime=%d current_mtime=%d cached_size=%d current_size=%d',
                    $mediaFileId,
                    $cachedMtime,
                    $sourceMtime,
                    $cachedSize,
                    $sourceSize,
                ), LogCategory::forClass(self::class));
            }
        }

        if (!$forceRefresh && $this->isCacheFresh($general, $sourceSize, $sourceMtime)) {
            $this->logger->debug('MediaInfo cache fresh for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return Result::successWithBool(false);
        }
        if ($this->heldFiles->isHeldWithoutReadSharing($filePath)) {
            return self::heldFileDeferral($filePath);
        }

        $this->logger->verbose(sprintf(
            'MediaInfo %s for media_file_id=%d source_mtime=%d source_size=%dB, regenerating',
            $forceRefresh ? 'force refreshing' : 'stale or missing',
            $mediaFileId,
            $sourceMtime,
            $sourceSize,
        ), LogCategory::forClass(self::class));

        $parseSpeed = $this->parseSpeed();
        $generateResult = $this->generateMediaInfoJson($mediaFileId, $filePath, $parseSpeed);
        if ($generateResult->isFailure()) {
            // A deadline that passed may be the file's doing or its share's. Any other
            // failure is the tool's, such as a missing binary, and says nothing about this file.
            // Neither does a read a task's time limit ended.
            if (!$this->execCommand->timedOut() || WorkStops::in($generateResult) !== null) {
                return $generateResult;
            }

            return $this->readAgainAfterTimeout($mediaFileId, $filePath, $sourceMtime, $sourceSize, $generateResult);
        }

        return $this->persistFromJson($generateResult->getValue(), $mediaFileId, $filePath, $sourceMtime, $sourceSize, $parseSpeed);
    }

    /**
     * Reads a file again after a read that hit its time limit, once the file's folder
     * answers, and stores the unreadable verdict only for a file that is the cause.
     *
     * A read that meets a share that stops answering waits in the kernel until the time
     * limit, which looks the same as a file that hangs mediainfo. The folder is asked
     * through {@see PathAnswerWait} after each timeout, and a silent folder is waited for
     * and says so. The verdict needs two timeouts in a row after each of which the folder
     * answered at once. One is not enough, because a share that answers again in the last
     * seconds of a read leaves the folder answering when the time limit hits. A file whose
     * folder goes silent on each of {@see MAX_READS_PER_FILE} reads fails without a
     * verdict, so the next scan reads it again.
     *
     * In a populate run a share that stays silent past its budget ends the reads, and the file
     * is left unread; see {@see awaitFolderOf()}.
     *
     * @param Result<mixed> $timeout The timed-out read.
     * @param bool $folderWasSilent Whether the folder was already found silent after this timeout.
     * @return Result<mixed> True once a row is written, as {@see refreshIfStale()} returns.
     */
    private function readAgainAfterTimeout(
        int $mediaFileId,
        string $filePath,
        int $sourceMtime,
        int $sourceSize,
        Result $timeout,
        bool $folderWasSilent = false,
    ): Result {
        if ($this->keepsTimedOutVerdict($mediaFileId, $sourceMtime, $sourceSize)) {
            $this->logger->notice(sprintf(
                NameMark::fromStars('MediaInfo timed out again on %s, so the file stays marked as unreadable. The next *Scan & Update* reads it once more, and a plain scan skips it until the file changes.'),
                LogText::path($filePath),
            ), LogCategory::forClass(self::LOG_CATEGORY));

            return Result::successWithBool(false);
        }
        $reads = 1;
        $quietTimeouts = 0;
        $last = $timeout;
        while (true) {
            // A folder the pool already found silent after this timeout answered since, and
            // asking it again would count the timeout as quiet.
            $waited = $folderWasSilent || $this->awaitFolderOf($filePath);
            $folderWasSilent = false;
            if ($this->shares?->holds($filePath) === true) {
                return $last;
            }
            $quietTimeouts = $waited ? 0 : $quietTimeouts + 1;
            if ($quietTimeouts >= 2) {
                return $this->recordUnreadable(
                    $mediaFileId,
                    $filePath,
                    $sourceMtime,
                    $sourceSize,
                    'MediaInfo timed out twice while its folder answered',
                    $last,
                    timedOut: true,
                );
            }
            if ($reads >= self::MAX_READS_PER_FILE) {
                $this->readsSpentOnASilentFolder = true;

                return Result::commandFailure(sprintf(
                    'MediaInfo could not read %s, because its folder stopped answering during each of %d reads. No verdict is stored, so the next scan reads it again.',
                    LogText::path($filePath),
                    $reads,
                ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::LOG_CATEGORY))->withCause($last);
            }

            $last->withLogLevel(LogLevel::Verbose)->log($this->resultHandler, __METHOD__);
            $this->logger->notice(sprintf(
                'MediaInfo timed out on %s, and %s. It is read again now.',
                LogText::path($filePath),
                $waited ? 'its folder did not answer until now' : 'its folder answers',
            ), LogCategory::forClass(self::LOG_CATEGORY));
            $reads++;
            $parseSpeed = $this->parseSpeed();
            $again = $this->generateMediaInfoJson($mediaFileId, $filePath, $parseSpeed);
            if ($again->isSuccess()) {
                return $this->persistFromJson($again->getValue(), $mediaFileId, $filePath, $sourceMtime, $sourceSize, $parseSpeed);
            }
            if (!$this->execCommand->timedOut() || WorkStops::in($again) !== null) {
                return $again;
            }
            $last = $again;
        }
    }

    /**
     * Parses one mediainfo answer and stores what it found.
     *
     * Two answers are the file's verdict rather than a broken run: a payload with no media
     * section that ffprobe cannot read either, and a record describing nothing that ffprobe
     * cannot improve on. Each leaves a row {@see isCacheFresh()} keeps until the file
     * changes. Output that is empty or does not parse is a broken run, which leaves nothing,
     * so the next scan reads the file again.
     *
     * @return Result<mixed> True once a row is written.
     */
    private function persistFromJson(
        string $mediainfoJson,
        int $mediaFileId,
        string $filePath,
        int $sourceMtime,
        int $sourceSize,
        ?MediaInfoParseSpeed $parseSpeed,
    ): Result {
        $createResult = $this->createMediaInfoRecordFromJson($mediainfoJson, $mediaFileId, $sourceMtime, $sourceSize);
        if ($createResult->isFailure()) {
            if (!$this->reportsNoMediaSection($mediainfoJson)) {
                return $createResult;
            }

            // A well-formed answer with no media section is the shape the fallback exists
            // for, arriving as a parse failure rather than as a parsed record describing
            // nothing: 11 of them on the test root, every one a path past MAX_PATH, which
            // ffprobe reads unaided.
            $recovered = $this->recoverFromEmptyMediaSection($filePath, $mediaFileId, $sourceMtime, $sourceSize);
            if ($recovered instanceof Result) {
                return $recovered;
            }
            if ($recovered === null) {
                return $this->recordUnreadable(
                    $mediaFileId,
                    $filePath,
                    $sourceMtime,
                    $sourceSize,
                    'MediaInfo found no media section, and ffprobe could not read it either',
                    $createResult,
                );
            }
            $record = $recovered;
        } else {
            /** @var MediaInfoRecord $record */
            $record = $createResult->getValue();
            $record = $record->withParseSpeed($parseSpeed);
            $record = $this->resolveRecordWithFallback($record, $filePath, $mediaFileId, $sourceMtime, $sourceSize);
            if ($record instanceof Result) {
                return $record;
            }
            if ($record->describesNoContent()) {
                return $this->recordUnreadable(
                    $mediaFileId,
                    $filePath,
                    $sourceMtime,
                    $sourceSize,
                    'MediaInfo described no content, and ffprobe could not read it either',
                );
            }
        }

        // The program that wrote the statistics tags, which MediaInfo does not name, is read with
        // the rest of the file, so the bitrate stored with the read trusts the tags that are its own.
        // A run that reads many files at once reads them together once its records are written.
        if ($this->writersToRead !== null && VideoBitrate::needsStatisticsWriter($record)) {
            $this->writersToRead[$mediaFileId] = $filePath;
        } else {
            $record = $this->statisticsWriters->complete($record, $filePath, $this->writerRun);
        }
        $replaceResult = $this->storeRecord($record);
        if ($replaceResult->isFailure()) {
            return $replaceResult;
        }

        return Result::successWithBool(true);
    }

    /**
     * Writes `$record`, or holds it for the write of the parallel populate in progress, which
     * then reports a file whose record it could not store as failed.
     *
     * @return Result<null>
     */
    private function storeRecord(MediaInfoRecord $record): Result
    {
        if ($this->writeBatch === null) {
            $stored = $this->mediainfoRepository->replaceRecord($record);
            if ($stored->isSuccess()) {
                $this->announceRead([$record->general->mediaFileId ?? 0]);
            }

            return $stored;
        }
        $this->writeBatch->hold($record, $this->monotonicClock->now());

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Tells `$onFilePopulated` what happened to a file, at once, or once its record is written
     * when the parallel populate in progress holds it, so a caller that reads the file's row on
     * hearing it was read finds the row.
     *
     * @param ?callable(int, string): void $onFilePopulated
     */
    private function tellStage(?callable $onFilePopulated, int $mediaFileId, string $stage): void
    {
        if ($onFilePopulated === null || $mediaFileId <= 0) {
            return;
        }
        if ($this->writeBatch?->holds($mediaFileId) === true) {
            $this->writeBatch->call($mediaFileId, $stage);

            return;
        }
        $onFilePopulated($mediaFileId, $stage);
    }

    /**
     * Writes the records the parallel populate in progress holds once they are due, or all of
     * them when `$finish`, and makes the hook calls that waited for them. A file whose record
     * was not stored moves from refreshed to failed in `$stats`.
     *
     * @param array{processed:int, skipped:int, refreshed:int, failed:int, gone:int} $stats
     * @param ?callable(int, string): void $onFilePopulated
     */
    private function writeHeldRecords(array &$stats, ?callable $onFilePopulated, bool $finish): void
    {
        $batch = $this->writeBatch;
        if ($batch === null || $batch->isEmpty() || (!$finish && !$batch->isDue($this->monotonicClock->now()))) {
            return;
        }
        $unstored = $this->writeRecords($batch->records(), MediaInfoWriteBatch::mayKeep($batch->count(), $finish));
        if ($unstored === null) {
            // Another connection is writing, so the records stay held and the reads go on, and
            // the next pass of the read pool tries again.
            return;
        }
        $calls = $batch->takeCalls();
        foreach ($calls as [$mediaFileId, $stage]) {
            if ($stage === 'after' && isset($unstored[$mediaFileId])) {
                $stats['refreshed']--;
                $stats['failed']++;
                $stage = 'failed';
            }
            if ($onFilePopulated !== null) {
                $onFilePopulated($mediaFileId, $stage);
            }
        }
    }

    /**
     * Tells an open New Subtitles page that the MediaInfo of these files was stored, so a row that
     * names its video by the file's name shows the resolution MediaInfo measured. Nothing is sent
     * while no such page listens, and a publish that fails only leaves the row as it is until the
     * page is drawn again.
     *
     * @param list<int> $mediaFileIds
     */
    private function announceRead(array $mediaFileIds): void
    {
        $this->publisher->publishMediaInfoRead(array_values(array_filter($mediaFileIds, static fn(int $id): bool => $id > 0)))->log($this->resultHandler, __METHOD__);
    }

    /**
     * Writes `$records` in one transaction and returns the media file IDs of those not stored, or
     * null when `$mayKeep` lets it leave them unwritten because another connection is writing.
     * Each file of a transaction that failed as a whole keeps the MediaInfo it had.
     *
     * @param list<MediaInfoRecord> $records
     * @return array<int, true>|null
     */
    private function writeRecords(array $records, bool $mayKeep): ?array
    {
        if ($records === []) {
            return [];
        }
        $startedAt = $this->monotonicClock->now();
        $written = $this->mediainfoRepository->replaceRecords($records, !$mayKeep)->log($this->resultHandler, __METHOD__);
        if ($written->isNoOp()) {
            return null;
        }
        $this->logger->debug(sprintf(
            'Wrote the MediaInfo of %s in one transaction in %.0f ms.',
            CountFormatter::withNoun(count($records), 'file', 'files'),
            ($this->monotonicClock->now() - $startedAt) * 1000,
        ), LogCategory::forClass(self::class));
        if ($written->isSuccess()) {
            $unstored = array_fill_keys($written->getValue(), true);
            $this->announceRead(array_values(array_filter(
                array_map(static fn(MediaInfoRecord $record): int => $record->general->mediaFileId ?? 0, $records),
                static fn(int $id): bool => !isset($unstored[$id]),
            )));

            return $unstored;
        }
        $this->logger->warning(sprintf(
            'The MediaInfo of %s could not be stored, so the next scan reads them again.',
            CountFormatter::withNoun(count($records), 'file', 'files'),
        ), LogCategory::forClass(self::class));

        return array_fill_keys(array_map(static fn(MediaInfoRecord $record): int => $record->general->mediaFileId ?? 0, $records), true);
    }

    /**
     * Stores the verdict for a file no reader could describe, and returns the failure that
     * says so.
     *
     * The verdict is a General row with the file's size and modification time and the
     * {@see MediaInfoGeneral::UNREADABLE_MISC_KEY} marker. {@see isCacheFresh()} keeps it,
     * and {@see MediaInfoRepository::getLiveMediaFileIdsWithoutMediaInfo()} skips it, until
     * either stat changes or a forced refresh, such as Re-read MediaInfo, asks again. With
     * `$timedOut` the marker says the reads met their time limit, and a Scan & Update then
     * reads the file once more, because a share that stalled on it may serve it later. Without
     * it every scan reads the file again, which costs 45 s a scan for a sparse 100 GB file
     * and an error a scan for a mode 000 file.
     *
     * The file is stat'ed again first. A file that went away or changed during the read,
     * such as a share that dropped, gets no verdict, so the next scan reads it again rather
     * than every file on that share being written off. So does a file another program holds
     * open without sharing reads, which returns {@see heldFileDeferral()} instead of a warning.
     *
     * The returned failure is a warning, logged once by the caller. It is the one Events
     * row the file produces until it changes, and `$cause` folds into that same line.
     *
     * @param Result<mixed>|null $cause The failure the verdict was reached from.
     * @return Result<never>
     */
    private function recordUnreadable(
        int $mediaFileId,
        string $filePath,
        int $sourceMtime,
        int $sourceSize,
        string $reason,
        ?Result $cause = null,
        bool $timedOut = false,
    ): Result {
        $message = 'MediaInfo could not read ' . $filePath . ': ' . $reason . '.';

        $statResult = $this->readSourceStats($filePath);
        if ($statResult->isFailure() || $statResult->getValue() !== [$sourceSize, $sourceMtime]) {
            $this->logger->verbose(
                'No unreadable verdict for media_file_id=' . $mediaFileId . ', because the file changed or went away during the read.',
                LogCategory::forClass(self::class),
            );
            $statResult->withLogLevel(LogLevel::Verbose)->log($this->resultHandler, __METHOD__);

            return self::unreadableFailure($message, $cause);
        }

        // A program that opened the file without read sharing after the check before the read
        // is the reason the read failed, not the file.
        if ($this->heldFiles->isHeldWithoutReadSharing($filePath)) {
            return $cause === null ? self::heldFileDeferral($filePath) : self::heldFileDeferral($filePath)->withCause($cause);
        }

        // A file the share stopped serving is not the file's verdict. On Windows the stat
        // above can answer from the client's cache while every open fails at once.
        if ($this->awaitFolderOf($filePath)) {
            $this->readMetASilentFolder = true;

            return self::unreadableFailure($message . ' Its folder did not answer, so no verdict is stored.', $cause);
        }

        $verdict = new MediaInfoRecord(general: new MediaInfoGeneral(
            mediaFileId: $mediaFileId,
            sourceMtime: $sourceMtime,
            sourceSize : $sourceSize,
        ));
        $replaceResult = $this->storeRecord($verdict->withUnreadableMarker($timedOut));
        if ($replaceResult->isFailure()) {
            return $replaceResult->withCause(self::unreadableFailure($message, $cause));
        }

        return self::unreadableFailure(
            $message . ($timedOut
                ? NameMark::fromStars(' It is read again when the file changes, once by each *Scan & Update*, or by *Re-read MediaInfo*.')
                : NameMark::fromStars(' It is read again when the file changes, or by *Re-read MediaInfo*.')),
            $cause,
        );
    }

    /**
     * Whether a read that just timed out was the one more try a Scan & Update gives a file
     * whose stored verdict is that its reads timed out. The verdict then stays as it is and
     * the file is not read a second time, so it costs the run one time limit.
     */
    private function keepsTimedOutVerdict(int $mediaFileId, int $sourceMtime, int $sourceSize): bool
    {
        if (!$this->readsTimedOutOnceMore) {
            return false;
        }
        $found = $this->mediainfoRepository->findGeneralByMediaFileId($mediaFileId)->log($this->resultHandler, __METHOD__);
        $general = $found->isSuccess() ? $found->getValue() : null;

        return $general instanceof MediaInfoGeneral
            && $general->readsTimedOut()
            && $general->sourceMtime === $sourceMtime
            && $general->sourceSize === $sourceSize;
    }

    /**
     * The outcome for a file another program holds open without sharing reads: no read, no
     * verdict and no warning, so it stays without a row and the next scan's gap fill reads it
     * again. A `Copy-Item` or Explorer copy holds its destination this way until it closes.
     *
     * @return Result<never>
     */
    private static function heldFileDeferral(string $filePath): Result
    {
        return Result::fileInUseNoOp(sprintf(
            'MediaInfo did not read %s, because another program has it open without sharing reads. No verdict is stored, so the next scan reads it again.',
            LogText::path($filePath),
        ), LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param Result<mixed>|null $cause
     * @return Result<never>
     */
    private static function unreadableFailure(string $message, ?Result $cause): Result
    {
        if ($cause === null) {
            return Result::invalidMetadataFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::invalidMetadataFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->withCause($cause);
    }

    /**
     *
     * @return Result<string>
     */
    private function generateMediaInfoJson(int $mediaFileId, string $filePath, MediaInfoParseSpeed $parseSpeed): Result
    {
        $this->logger->debug('Running MediaInfo command for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
        $refusal = $this->mediainfoReadPool->refusal($filePath);
        if ($refusal !== null) {
            $this->execCommand->clearOutput();
            $this->logger->warning('MediaInfo was not given the file. ' . $refusal . ' ' . LogText::path($filePath), LogCategory::forClass(self::class));

            return Result::successWithString(MediaInfoReadCommand::NOTHING_READ);
        }
        $command = $this->toolPaths->commandLine(ExternalTool::MediaInfo)
            ->with('--Output=JSON', ...$parseSpeed->arguments())
            ->with(WindowsLongPath::forToolArgument($filePath));

        $execResult = $this->execCommand->runWithTimeout(
            $command,
            SettingsRegistry::MEDIAINFO_COMMAND_TIMEOUT_BASE_SECONDS,
            maxOutputBytes: SettingsRegistry::MEDIAINFO_OUTPUT_MAX_BYTES,
        );
        if ($this->execCommand->outputLimitReached() || $this->execCommand->crashed()) {
            $this->logger->warning(($this->execCommand->crashed()
                ? 'MediaInfo stopped on an error of its own while it read the file. '
                : 'MediaInfo wrote more than it may about the file, so it was ended. ') . LogText::path($filePath), LogCategory::forClass(self::class));

            return Result::successWithString(MediaInfoReadCommand::NOTHING_READ);
        }
        if ($execResult->isFailure()) {
            // MediaInfo 26.12 and later end with exit code 1 on a file they cannot open, and give the
            // same answer with no media section that earlier releases gave with exit code 0, so it is
            // the answer here too and the caller asks ffprobe about the file.
            if ($this->execCommand->returnCode() === 1 && !$this->execCommand->timedOut() && $this->reportsNoMediaSection($this->execCommand->stdout())) {
                return Result::successWithString($this->execCommand->stdout());
            }

            return Result::invalidMetadataFailure('MediaInfo could not read ' . LogText::path($filePath))->withCause($execResult);
        }

        return Result::successWithString($this->execCommand->output());
    }

    /**
     * The level a read here uses, which is the one a scan reads at, or the detailed level for the
     * files a caller named. See {@see DetailedMediaInfoMode}.
     */
    private function parseSpeed(): MediaInfoParseSpeed
    {
        if ($this->readsInDetail) {
            return MediaInfoParseSpeed::detailed();
        }

        return DetailedMediaInfoMode::fromStored($this->config->settingString(DetailedMediaInfoMode::SETTING))->scanSpeed();
    }

    /**
     * Reads the Detailed MediaInfo of a file whose stored row a fast read wrote, and stores it.
     *
     * It is the one read outside a scan that a scan's fast read owes a file, which
     * docs/LIBRARY_SCAN_CONTRACT.md "Detailed MediaInfo" approves. A task a trigger started calls
     * it for one file at a time, just before it acts on a file whose fast read can hide a value
     * the task uses. Read Detailed MediaInfo reads through {@see readDetailedFiles()} instead,
     * several files at once.
     *
     * A file whose stored row is already detailed, or that has no row, is left as it is and
     * answers false. A read that fails keeps what the fast read found. When the failure is the
     * file's own, a read that timed out or answered nothing while the file's folder answers,
     * the row is marked with {@see MediaInfoGeneral::DETAILED_UNREADABLE_MISC_KEY}, so the
     * background read does not try the file again on every run. A file another program holds
     * open, or whose folder does not answer, gets no mark and is read again later.
     *
     * The read is stored, or the row marked, only while the stored row is still the fast row the
     * read began from, checked in the transaction of the write. A task that installs a new file
     * and writes its row while the read runs keeps its row, and the file answers false.
     *
     * A caller that reads many files one after another passes one
     * {@see SilentShareBudget} for all of them, so a share that stops answering costs the run the
     * scan's silent-share budget once and is then given up: a file under it is not stat'ed or
     * read, and the caller asks the budget which shares it gave up. Without a budget a silent
     * folder is waited for with no limit, as a task that is about to act on the file needs.
     *
     * @return Result<mixed> True when the detailed read was stored, false when there was nothing to read or the row changed while it was read.
     */
    public function readDetailed(int $mediaFileId, string $filePath, ?SilentShareBudget $shares = null): Result
    {
        if ($shares === null) {
            return $this->readDetailedWithin($mediaFileId, $filePath);
        }
        $previous = $this->shares;
        $this->shares = $shares;
        try {
            if ($shares->holds($filePath)) {
                return self::givenUpShareFailure($filePath);
            }

            return $this->readDetailedWithin($mediaFileId, $filePath);
        } finally {
            $this->shares = $previous;
        }
    }

    /**
     * Reads the Detailed MediaInfo of many files through the read pool, as many at once as
     * MediaInfo Workers allows, and stores each read as {@see readDetailed()} stores one.
     *
     * Under Automatic the number of reads at once follows a {@see MediaInfoReadPace} of its own,
     * which starts low and adds a read only while that reads clearly faster, so a single
     * spinning drive that slows down with more reads settles on fewer. A number set by hand is
     * used as it is. The files are read in the order `$nextFiles` hands them, and the pool asks
     * for the next ones the moment a read slot is free.
     *
     * `$onRead` is told each file's outcome as readDetailed() answers it: true for a stored
     * read, false for a file with nothing to read or whose row changed while it was read, and a
     * failure otherwise. A file under a share `$shares` gave up is not stat'ed or read, and is
     * handed over with a failure. Once `$stopRequested` answers true, which the pool asks about
     * once a second, the reads that run are ended, no read starts, and the files not read are
     * not handed over, so the next run reads them.
     *
     * @param \Closure(): array<int, string> $nextFiles The next files by id and path, in the
     *        order to read them, or none once no file is left.
     * @param int $total How many files the run has at most, so a run of a few files starts no
     *        more reads than it has files.
     * @param \Closure(int, string, Result<mixed>): void $onRead
     * @param \Closure(): bool $stopRequested
     * @return Result<null> A failure only when MediaInfo cannot be started.
     */
    public function readDetailedFiles(\Closure $nextFiles, int $total, SilentShareBudget $shares, \Closure $onRead, \Closure $stopRequested): Result
    {
        $ceiling = max(1, $this->config->getMediaInfoWorkers());
        $this->detailedReadPace = $this->paceUpTo($this->detailedReadPace, $ceiling);
        $concurrency = min($ceiling, max(1, $total));
        $this->detailedReads = min($concurrency, $this->detailedReadPace?->limit() ?? $concurrency);
        $hold = StoppableWorkHold::over($shares, $stopRequested, $this->monotonicClock);
        /** @var array<int, MediaInfoGeneral> $readFrom The fast row each queued read began from. */
        $readFrom = [];
        // The files `$nextFiles` handed over that are not checked yet. The pool asks for a few
        // at a time while its reads run, so they are checked while the files before them are
        // read, as a scan's files are.
        /** @var array<int, string> $unchecked */
        $unchecked = [];
        $nextItems = function (int $most = SettingsRegistry::MEDIAINFO_STAT_ASK_BATCH) use ($nextFiles, $hold, $shares, $onRead, &$readFrom, &$unchecked): array {
            while (!$hold->stopsNow()) {
                if ($unchecked === []) {
                    $unchecked = $nextFiles();
                    if ($unchecked === []) {
                        return [];
                    }
                }
                $files = array_slice($unchecked, 0, max(1, $most), true);
                $unchecked = array_slice($unchecked, count($files), null, true);
                $items = $this->detailedWorkItems($files, $shares, $onRead, $readFrom);
                if ($items !== []) {
                    return $items;
                }
                $most = SettingsRegistry::MEDIAINFO_STAT_ASK_BATCH;
            }

            return [];
        };

        $previous = $this->shares;
        $this->shares = $shares;
        $this->answeredAt = [];
        $this->reportedFolders = [];
        try {
            $first = $nextItems(SettingsRegistry::MEDIAINFO_STAT_TOP_UP_FILES);
            if ($first === []) {
                return Result::success('No file was left to read in detail.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            $deadline = MediaInfoReadPool::deadlineSeconds($concurrency);
            // A read whose deadline passed while its folder answers, with the payload it gave and
            // the row it began from. It is read once more alone after the pool, see below.
            /** @var list<array{array<string, mixed>, MediaInfoGeneral}> $timedOut */
            $timedOut = [];
            // A read that has run for a patience may be waiting on its share, so the share is
            // asked, within its budget.
            $onQuiet = function (string $filePath) use ($shares): void {
                if (!$shares->holds($filePath)) {
                    $this->awaitFolderOf($filePath);
                }
            };
            $ran = $this->mediainfoReadPool->run(
                $first,
                $concurrency,
                function (array $payloads) use ($shares, $onRead, &$readFrom, $deadline, &$timedOut): void {
                    foreach ($payloads as $payload) {
                        $this->handDetailedPayload($payload, $shares, $onRead, $readFrom, $deadline, false, $timedOut);
                    }
                    if ($this->detailedReadPace !== null) {
                        $this->detailedReads = $this->detailedReadPace->limit();
                    }
                },
                $nextItems,
                $hold,
                $onQuiet,
                $this->detailedReadPace,
                MediaInfoParseSpeed::detailed(),
            );
            if ($this->detailedReadPace !== null) {
                $this->logger->verbose($this->detailedReadPace->summary(), LogCategory::forClass(self::class));
            }
            if ($ran->isFailure()) {
                return self::poolNotStarted($ran);
            }
            if ($timedOut !== [] && !$hold->stopsNow()) {
                // Reads at once share the drive or the link, so a read can pass its deadline only
                // because the others slowed it. Each such file is read once more alone, as a
                // library scan reads it, and only a read that passes its deadline alone too, while
                // its folder answers, marks the file. A stop leaves them for the next run.
                $again = $this->readTimedOutAgainAlone($timedOut, $shares, $onRead, $hold, $onQuiet);
                if ($again->isFailure()) {
                    return $again;
                }
            }

            return Result::success(NameMark::fromStars('*Detailed MediaInfo* reads finished.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        } finally {
            $this->shares = $previous;
            $this->answeredAt = [];
            $this->reportedFolders = null;
        }
    }

    /**
     * The failure of a detailed run the read pool could not start, which names the pool's own
     * reason, such as the missing program or what `proc_open()` said, and keeps it as its cause.
     *
     * @param Result<mixed> $ran
     * @return Result<null>
     */
    private static function poolNotStarted(Result $ran): Result
    {
        return Result::commandFailure(NameMark::fromStars('MediaInfo could not be started, so no *Detailed MediaInfo* was read: ') . $ran->getMessage())
            ->withCategory(LogCategory::forClass(self::class))->withCause($ran);
    }

    /**
     * What a task monitor shows about the number of detailed reads at once: the number in use
     * and, under Automatic, whether it is still measured, such as "measuring with 2 reads at
     * once".
     */
    public function detailedReadsNote(): string
    {
        if ($this->detailedReadPace !== null) {
            return $this->detailedReadPace->note();
        }

        return $this->detailedReads === 1 ? '1 read at a time' : $this->detailedReads . ' reads at once';
    }

    /**
     * The pool's work items for `$files`, each stat'ed after one question to its share. A file
     * that is not to be read is handed to `$onRead` with its answer here.
     *
     * @param array<int, string> $files
     * @param \Closure(int, string, Result<mixed>): void $onRead
     * @param array<int, MediaInfoGeneral> $readFrom
     * @return list<array{mediaFileId: int, filePath: string, sourceSize: int, sourceMtime: int}>
     */
    private function detailedWorkItems(array $files, SilentShareBudget $shares, \Closure $onRead, array &$readFrom): array
    {
        $this->askBeforeStat($shares, array_values($files));
        $items = [];
        foreach ($files as $mediaFileId => $filePath) {
            $begun = $shares->holds($filePath) ? self::givenUpShareFailure($filePath) : $this->beginDetailedRead($mediaFileId, $filePath);
            if ($begun instanceof Result) {
                $onRead($mediaFileId, $filePath, $begun);
                continue;
            }
            [$general, $sourceSize, $sourceMtime] = $begun;
            $readFrom[$mediaFileId] = $general;
            $items[] = ['mediaFileId' => $mediaFileId, 'filePath' => $filePath, 'sourceSize' => $sourceSize, 'sourceMtime' => $sourceMtime];
        }

        return $items;
    }

    /**
     * Reads each file of `$timedOut` once more, one at a time through the pool, and hands each
     * outcome to `$onRead`. A read that passes its deadline again marks its file, unless its
     * folder does not answer. See {@see readDetailedFiles()}.
     *
     * @param list<array{array<string, mixed>, MediaInfoGeneral}> $timedOut
     * @param \Closure(int, string, Result<mixed>): void $onRead
     * @param \Closure(string): void $onQuiet
     * @return Result<mixed>
     */
    private function readTimedOutAgainAlone(array $timedOut, SilentShareBudget $shares, \Closure $onRead, StoppableWorkHold $hold, \Closure $onQuiet): Result
    {
        /** @var array<int, MediaInfoGeneral> $readFrom */
        $readFrom = [];
        $items = [];
        foreach ($timedOut as [$payload, $general]) {
            $mediaFileId = Cast::toInt($payload['mediaFileId'] ?? 0);
            $filePath = Cast::toString($payload['filePath'] ?? '');
            if ($shares->holds($filePath)) {
                $onRead($mediaFileId, $filePath, self::givenUpShareFailure($filePath));
                continue;
            }
            $readFrom[$mediaFileId] = $general;
            $items[] = [
                'mediaFileId' => $mediaFileId,
                'filePath'    => $filePath,
                'sourceSize'  => Cast::toInt($payload['sourceSize'] ?? 0),
                'sourceMtime' => Cast::toInt($payload['sourceMtime'] ?? 0),
            ];
        }
        if ($items === []) {
            return Result::success();
        }
        $this->logger->notice(sprintf(
            'MediaInfo timed out on %s while other reads ran beside %s, so %s read once more alone.',
            CountFormatter::withNoun(count($items), 'file', 'files'),
            count($items) === 1 ? 'it' : 'them',
            count($items) === 1 ? 'it is' : 'each is',
        ), LogCategory::forClass(self::LOG_CATEGORY));
        $deadline = MediaInfoReadPool::deadlineSeconds(1);
        $ran = $this->mediainfoReadPool->run(
            $items,
            1,
            function (array $payloads) use ($shares, $onRead, &$readFrom, $deadline): void {
                // The reads run alone now, so a deadline that passes is the file's verdict.
                $none = [];
                foreach ($payloads as $payload) {
                    $this->handDetailedPayload($payload, $shares, $onRead, $readFrom, $deadline, true, $none);
                }
            },
            null,
            $hold,
            $onQuiet,
            null,
            MediaInfoParseSpeed::detailed(),
        );
        if ($ran->isFailure()) {
            return self::poolNotStarted($ran);
        }

        return Result::success();
    }

    /**
     * Stores one payload of a detailed read and hands its outcome to `$onRead`. A file the stop
     * held is not handed over, and one its share's silence held is handed over with a failure.
     *
     * A read whose deadline passed is the file's verdict only when nothing else can have slowed
     * it. Unless `$readsAlone`, the reads ran beside others, so such a read whose folder answers
     * goes into `$timedOut`, without being handed over, to be read once more alone. A read that
     * ran alone and passed its deadline marks the file as one whose detailed read fails.
     *
     * @param array<string, mixed> $payload
     * @param \Closure(int, string, Result<mixed>): void $onRead
     * @param array<int, MediaInfoGeneral> $readFrom
     * @param list<array{array<string, mixed>, MediaInfoGeneral}> $timedOut
     */
    private function handDetailedPayload(array $payload, SilentShareBudget $shares, \Closure $onRead, array &$readFrom, int $deadline, bool $readsAlone, array &$timedOut): void
    {
        $mediaFileId = Cast::toInt($payload['mediaFileId'] ?? 0);
        $filePath = Cast::toString($payload['filePath'] ?? '');
        $general = $readFrom[$mediaFileId] ?? null;
        unset($readFrom[$mediaFileId]);
        if ($general === null) {
            return;
        }
        $status = Cast::toString($payload['status'] ?? '');
        if ($status === MediaInfoReadPool::STATUS_HELD) {
            if ($shares->holds($filePath)) {
                $onRead($mediaFileId, $filePath, self::givenUpShareFailure($filePath));
            }

            return;
        }
        $error = Cast::toString($payload['error'] ?? 'MediaInfo could not read ' . $filePath);
        if ($status === MediaInfoReadPool::STATUS_UNREADABLE && !$readsAlone) {
            // The read ran for its whole deadline, which a share that proves silent spent from
            // its budget already. A folder that does not answer leaves the file for a later run.
            $shares->statHeld($filePath, (float) $deadline);
            if ($this->awaitFolderOf($filePath)) {
                $onRead($mediaFileId, $filePath, $shares->holds($filePath)
                    ? self::givenUpShareFailure($filePath)
                    : Result::commandFailure(NameMark::fromStars('MediaInfo could not read the *Detailed MediaInfo* of ') . LogText::path($filePath) . ', so the file keeps what the fast read found. Its folder did not answer, so it is read again later.', LogLevel::Notice)
                        ->withCategory(LogCategory::forClass(self::LOG_CATEGORY)));

                return;
            }
            $timedOut[] = [$payload, $general];

            return;
        }
        $onRead($mediaFileId, $filePath, match ($status) {
            'refreshed' => $this->storeDetailedRead(
                $mediaFileId,
                $general,
                $filePath,
                Cast::toString($payload['mediainfoJson'] ?? ''),
                Cast::toInt($payload['sourceSize'] ?? 0),
                Cast::toInt($payload['sourceMtime'] ?? 0),
            ),
            // The read's own deadline passed, which may be the file's doing or its share's, as
            // a single read's timeout may.
            MediaInfoReadPool::STATUS_UNREADABLE => $this->detailedReadFailure($general, $filePath, Result::commandFailure($error), (float) $deadline, false),
            // MediaInfo was ended from outside or answered nothing at all, which says nothing
            // about the file.
            default => $this->detailedReadFailure($general, $filePath, Result::commandFailure($error), 0.0, true),
        });
    }

    /**
     * The failure of a read that was not tried, because its share stopped answering earlier in
     * the run.
     *
     * @return Result<never>
     */
    private static function givenUpShareFailure(string $filePath): Result
    {
        return Result::fileSystemFailure(
            NameMark::fromStars('MediaInfo did not read the *Detailed MediaInfo* of ') . LogText::path($filePath) . ', because its share stopped answering earlier in this run.',
            LogLevel::Verbose,
        )->withCategory(LogCategory::forClass(self::LOG_CATEGORY));
    }

    /**
     * {@see readDetailed()} under the budget already in place, or with no limit when none is.
     *
     * @return Result<mixed>
     */
    private function readDetailedWithin(int $mediaFileId, string $filePath): Result
    {
        $begun = $this->beginDetailedRead($mediaFileId, $filePath);
        if ($begun instanceof Result) {
            return $begun;
        }
        [$general, $sourceSize, $sourceMtime] = $begun;

        $readStartedAt = $this->monotonicClock->now();
        $generateResult = $this->generateMediaInfoJson($mediaFileId, $filePath, MediaInfoParseSpeed::detailed());
        $readSeconds = $this->monotonicClock->now() - $readStartedAt;
        if ($generateResult->isFailure()) {
            return $this->detailedReadFailure($general, $filePath, $generateResult, $readSeconds, !$this->execCommand->timedOut() || WorkStops::in($generateResult) !== null);
        }

        return $this->storeDetailedRead($mediaFileId, $general, $filePath, $generateResult->getValue(), $sourceSize, $sourceMtime);
    }

    /**
     * What a detailed read of a file starts from: its stored fast row and the size and modified
     * time the read is stored with, or the answer for a file that is not to be read, which is
     * false for a file whose stored row is not a fast one, or the failure that stopped it.
     *
     * @return array{MediaInfoGeneral, int, int}|Result<mixed>
     */
    private function beginDetailedRead(int $mediaFileId, string $filePath): array|Result
    {
        $findResult = $this->mediainfoRepository->findGeneralByMediaFileId($mediaFileId);
        if ($findResult->isFailure()) {
            return $findResult;
        }
        $general = $findResult->getValue();
        if (!$general instanceof MediaInfoGeneral || !$general->isFastRead()) {
            return Result::successWithBool(false);
        }
        $statResult = $this->readSourceStats($filePath);
        if ($statResult->isFailure()) {
            return $statResult;
        }
        [$sourceSize, $sourceMtime] = $statResult->getValue();
        if ($this->heldFiles->isHeldWithoutReadSharing($filePath)) {
            return self::heldFileDeferral($filePath);
        }

        return [$general, $sourceSize, $sourceMtime];
    }

    /**
     * Stores what a detailed read of a file answered over the fast row it began from, or marks
     * that row when the answer describes nothing. See {@see readDetailed()}.
     *
     * @return Result<mixed> True when the read was stored, false when the row changed while it was read.
     */
    private function storeDetailedRead(int $mediaFileId, MediaInfoGeneral $general, string $filePath, string $mediainfoJson, int $sourceSize, int $sourceMtime): Result
    {
        $speed = MediaInfoParseSpeed::detailed();
        $createResult = $this->createMediaInfoRecordFromJson($mediainfoJson, $mediaFileId, $sourceMtime, $sourceSize);
        $record = null;
        if ($createResult->isSuccess()) {
            /** @var MediaInfoRecord $created */
            $created = $createResult->getValue();
            $record = $created->describesNoContent() ? null : $this->statisticsWriters->complete($created->withParseSpeed($speed), $filePath);
        }
        if ($record === null) {
            return $this->detailedReadFailure($general, $filePath, Result::successWithString($mediainfoJson), 0.0, false);
        }

        // A task can install a new file and write its row while the read runs, and then the
        // read describes bytes that are gone, so it is stored only over the row it began from.
        $replaceResult = $this->mediainfoRepository->replaceRecordOver($record, $general);
        if ($replaceResult->isFailure()) {
            return $replaceResult;
        }
        if ($replaceResult->getValue() !== true) {
            $this->logger->verbose(NameMark::fromStars('The *Detailed MediaInfo* of ') . LogText::path($filePath) . ' was not stored, because its stored MediaInfo was written again while it was read.', LogCategory::forClass(self::class));

            return Result::successWithBool(false);
        }
        $this->logger->verbose('Read the Detailed MediaInfo of ' . LogText::path($filePath), LogCategory::forClass(self::class));
        $this->announceRead([$record->general->mediaFileId ?? 0]);

        return Result::successWithBool(true);
    }

    /**
     * The failure of a detailed read that stored nothing, with the row marked when the failure
     * is the file's own. See {@see readDetailed()}.
     *
     * @param Result<mixed> $read The read that failed, or that answered nothing usable.
     * @param float $readSeconds How long the read ran, which a share that proves silent spent
     *        from its budget already.
     * @param bool $toolFailed Whether MediaInfo itself failed, such as a missing program or a
     *        read ended from outside, rather than the read of the file timing out or
     *        answering nothing.
     * @return Result<never>
     */
    private function detailedReadFailure(MediaInfoGeneral $readFrom, string $filePath, Result $read, float $readSeconds, bool $toolFailed): Result
    {
        $message = NameMark::fromStars('MediaInfo could not read the *Detailed MediaInfo* of ') . $filePath . ', so the file keeps what the fast read found.';
        if ($toolFailed) {
            // The tool could not run, which says nothing about this file.
            return Result::commandFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::LOG_CATEGORY))->withCause($read);
        }
        if ($this->heldFiles->isHeldWithoutReadSharing($filePath)) {
            return self::heldFileDeferral($filePath);
        }
        // A read the share held until it failed was silence already, which counts toward the
        // budget once the folder proves silent too.
        $this->shares?->statHeld($filePath, $readSeconds);
        if ($this->awaitFolderOf($filePath)) {
            return Result::commandFailure($message . ' Its folder did not answer, so it is read again later.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::LOG_CATEGORY));
        }
        // A file that a task moved or renamed while it was read answered nothing at the place it left.
        // Its stored MediaInfo follows it, so a mark would keep it from being read at its new place.
        if ($this->readSourceStats($filePath)->isFileNotFoundFailure()) {
            return Result::fileNotFoundFailure(LogText::path($filePath) . ' was moved, replaced, or removed while its MediaInfo was read.')
                ->withCategory(LogCategory::forClass(self::LOG_CATEGORY));
        }
        $this->mediainfoRepository->markDetailedUnreadable($readFrom)->log($this->resultHandler, __METHOD__);
        $message .= NameMark::fromStars(' It is read again when the file changes, or when *Read Detailed MediaInfo* is run on it.');

        return self::unreadableFailure($message, $read->isFailure() ? $read : null);
    }

    /**
     *
     * @return Result<MediaInfoRecord>
     */
    private function createMediaInfoRecordFromJson(string $mediainfoJson, int $mediaFileId, int $sourceMtime, int $sourceSize): Result
    {
        $jsonData = Json::decodeValue($mediainfoJson, $jsonError, true, 512, JSON_BIGINT_AS_STRING);
        if ($jsonError !== null) {
            return Result::invalidJsonFailure($jsonError);
        }

        if (!is_array($jsonData) || !isset($jsonData['media']) || !is_array($jsonData['media'])) {
            return Result::invalidMetadataFailure('MediaInfo output missing media section for media_file_id=' . $mediaFileId);
        }
        /** @var array<string, mixed> $jsonData */

        $record = $this->mediainfoJsonParser->parse($jsonData, $mediaFileId, $sourceMtime, $sourceSize);

        if ($record->general === null) {
            return Result::invalidMetadataFailure('MediaInfo output missing General track for media_file_id=' . $mediaFileId);
        }

        $this->logger->debug('Parsed MediaInfo command output for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));

        return Result::successWithObject($record);
    }

    /**
     * The record to persist: mediainfo's, unless mediainfo read nothing and ffprobe can do
     * better.
     *
     * This is the fallback's only trigger, and it sits between parsing and persisting.
     * mediainfo succeeds on these files: it exits 0 and returns a well-formed General track
     * carrying a version, a file size and the file's dates, and nothing else. No error is
     * raised, so there is no failure branch to hang a fallback on, and the parsed record is
     * the only place the truth is visible, one step before a useless row is written.
     *
     * The condition is narrow: a fresh mediainfo probe that produced a record describing no
     * content. A healthy library therefore never invokes ffprobe, which matters because
     * ffprobe costs about 43 ms per file against mediainfo's 13 ms and cannot be batched.
     * On a large library it fires for 365 files, once.
     *
     * When ffprobe cannot help either, the record still describes nothing, and
     * {@see persistFromJson()} stores the unreadable verdict through {@see recordUnreadable()},
     * which logs it and counts it as a failure.
     *
     * @param MediaInfoRecord $record The parsed mediainfo record.
     * @return MediaInfoRecord|Result<never> A failure when a task's time limit ended ffprobe's read.
     */
    private function resolveRecordWithFallback(
        MediaInfoRecord $record,
        string $filePath,
        int $mediaFileId,
        int $sourceMtime,
        int $sourceSize,
    ): MediaInfoRecord|Result {
        if (!$record->describesNoContent()) {
            return $record;
        }
        $header = $this->fromHeader($filePath, $mediaFileId, $sourceMtime, $sourceSize);
        if ($header !== null) {
            return $header;
        }

        $probeResult = $this->ffprobeFallback->probe($filePath, $mediaFileId, $sourceMtime, $sourceSize)
            ->log($this->resultHandler, __METHOD__);
        if (!$probeResult->isFailure()) {
            /** @var MediaInfoRecord $recovered */
            $recovered = $probeResult->getValue();

            return $recovered;
        }
        if (WorkStops::in($probeResult) !== null) {
            return $probeResult;
        }

        $this->logger->verbose(sprintf(
            'No prober could describe media_file_id=%d (%s): %s',
            $mediaFileId,
            LogText::path($filePath),
            $probeResult->getMessage(),
        ), LogCategory::forClass(self::class));

        return $record;
    }

    /**
     * The record a file's own header gives where MediaInfo described nothing, which is the record
     * of an OptimFROG file, whose header holds its length and its sound and which MediaInfo and
     * ffprobe do not read, or null for any other file. It is read before ffprobe, because ffprobe
     * refuses an OptimFROG file and a scan would otherwise log the file as one MediaInfo could not read.
     */
    private function fromHeader(string $filePath, int $mediaFileId, int $sourceMtime, int $sourceSize): ?MediaInfoRecord
    {
        if ($filePath === '') {
            return null;
        }
        $record = $this->optimFrog->read($filePath, $mediaFileId, $sourceMtime, $sourceSize);
        if ($record !== null) {
            $this->logger->verbose(sprintf(
                'Read media_file_id=%d from its OptimFROG header: %s',
                $mediaFileId,
                LogText::path($filePath),
            ), LogCategory::forClass(self::class));
        }

        return $record;
    }
}
