<?php

declare(strict_types=1);

namespace App\Library\Libraries\Location;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Files\AppFileBoundary;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use App\Core\Utils\ResultHandler;
use App\Library\Services\LibraryConfigSyncService;
use App\Library\Services\LibraryWriteOrigin;

/**
 * Moves every stored path from one media location to another in place, so a library that
 * moved, or a database copied to a machine that reaches the files by another path, keeps
 * its rows, ids and side tables and needs no rescan.
 *
 * {@see preview()} reads and refuses. {@see move()} repeats the preview, then rewrites the
 * database, the app settings and config.json in one transaction, so a failure anywhere leaves
 * both stores as they were. {@see MediaLocationMoveJournal} covers a process that dies
 * between the config.json write and the commit. docs/PATHS.md "Change Media Location" is the
 * design.
 */
class MediaLocationMover
{
    /** Files sampled per library path, before {@see SAMPLE_TOTAL} caps the whole sample. */
    public const int SAMPLE_PER_PATH = 20;

    public const int SAMPLE_TOTAL = 400;

    /**
     * The sample cap of a preview on the request path, such as the Change Media Location
     * dialog's. One check costs about 80 ms on an SSH mount when each sampled file sits in its
     * own folder, so the full sample took 32 s and passed PHP's 30 s limit. The move itself
     * still checks {@see SAMPLE_TOTAL} files before it writes.
     */
    public const int QUICK_SAMPLE_TOTAL = 100;

    /** The share of sampled files that must match before a move runs, in percent. */
    public const int SAMPLE_MATCH_PERCENT = 90;

    private const int LISTED_MISSES = 10;

    private const int LISTED_CONFLICTS = 3;

    private const string SYNC_DIRECTION = 'media_location_move';

    private readonly SqliteTransactionRunner $transactionRunner;

    public function __construct(
        private readonly MediaLocationMoveRepository $repository,
        private readonly MediaLocationMoveJournal    $journal,
        private readonly MediaLocationFileCheck      $fileCheck,
        private readonly AppSettingsRepository       $appSettingsRepository,
        private readonly ConfigJsonStore             $configJsonStore,
        private readonly Config                      $config,
        private readonly LibraryConfigSyncService    $libraryConfigSyncService,
        private readonly VersionedCache              $versionedCache,
        private readonly ResultHandler               $resultHandler,
        private readonly LoggerInterface             $logger,
        MainDatabase                                 $mainDatabase,
        SqliteRunnerFactory                          $sqliteRunnerFactory,
    ) {
        $this->transactionRunner = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $this->logger);
    }

    /**
     * How many live files an edit of a library path from `$oldPath` to `$newPath` leaves
     * indexed at the old path. It is zero when the edit is no location move: the two name
     * one folder, one lies inside the other, or the old path holds no live file.
     *
     * @return Result<int>
     */
    public function filesLeftBehind(string $oldPath, string $newPath): Result
    {
        $move = MediaLocationMove::fromInput($oldPath, $newPath);
        if ($move->isFailure() || PathNormalizer::equalsOnDisk($oldPath, $newPath)) {
            return Result::successWithInt(0, 'The path edit is no location move.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $this->repository->liveFilesUnder($move->getValue()->oldPrefix)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Everything the move would do and every reason it would not run, from a sample of at most
     * `$sampleTotal` files. It writes nothing.
     *
     * @return Result<MediaLocationMovePreview>
     */
    public function preview(MediaLocationMove $move, int $sampleTotal = self::SAMPLE_TOTAL): Result
    {
        $refusals = [];
        // A move marks config.json synced, so a removal in it that no start has met is held first.
        $held = $this->libraryConfigSyncService->heldRefusal(LibraryWriteOrigin::ConfigFile);
        if ($held !== null) {
            $refusals[] = ReaderMessage::of($held);
            $held->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
        }

        $libraryPathsResult = $this->repository->libraryPaths()->log($this->resultHandler, __METHOD__);
        if ($libraryPathsResult->isFailure()) {
            return $libraryPathsResult;
        }
        $covered = [];
        $otherLibraries = [];
        foreach ($libraryPathsResult->getValue() as $row) {
            if (!$row['active']) {
                continue;
            }
            if ($move->covers($row['path'])) {
                $covered[] = $row['path'];
                if ($move->libraryId > 0 && $row['library_id'] !== $move->libraryId) {
                    $otherLibraries[] = $row['path'];
                }
                continue;
            }
            if (PathNormalizer::isDescendantOrSelf($move->oldPrefix, $row['path'])) {
                $refusals[] = sprintf('%s lies inside the library path %s. Choose that library path or a folder above it, because part of a library cannot move.', $move->oldPrefix, $row['path']);
            }
        }
        if ($otherLibraries !== []) {
            $refusals[] = sprintf(
                "%s also holds %s of other libraries, such as %s. Change each library's location on its own, or use Change Location for All Libraries.",
                $move->oldPrefix,
                CountFormatter::withNoun(count($otherLibraries), 'library path', 'library paths'),
                implode(', ', array_slice($otherLibraries, 0, self::LISTED_CONFLICTS)),
            );
        }
        if ($covered === [] && $refusals === []) {
            $refusals[] = sprintf('No library path is at or under %s.', $move->oldPrefix);
        }

        $conflictsResult = $this->repository->conflictsUnder($move->newPrefix)->log($this->resultHandler, __METHOD__);
        if ($conflictsResult->isFailure()) {
            return $conflictsResult;
        }
        $conflicts = $conflictsResult->getValue();
        if ($conflicts['live_files'] > 0 || $conflicts['titles'] > 0 || $conflicts['library_paths'] > 0) {
            $examplesResult = $this->repository->conflictExamples($move->newPrefix, self::LISTED_CONFLICTS)->log($this->resultHandler, __METHOD__);
            if ($examplesResult->isFailure()) {
                return $examplesResult;
            }
            $refusals[] = sprintf(
                '%s already holds %s, %s, and %s in the index, such as %s, so the move would leave two rows for one file.',
                $move->newPrefix,
                CountFormatter::withNoun($conflicts['live_files'], 'file', 'files'),
                CountFormatter::withNoun($conflicts['titles'], 'title', 'titles'),
                CountFormatter::withNoun($conflicts['library_paths'], 'library path', 'library paths'),
                implode(', ', $examplesResult->getValue()),
            );
        }

        $reachable = $this->fileCheck->isDirectory($move->newPrefix);
        if (!$reachable) {
            $explanation = PathReachability::explain($move->newPrefix);
            $refusals[] = trim(sprintf('%s does not open as a folder. %s', $move->newPrefix, $explanation));
        }

        $countsResult = $this->repository->countUnder($move->oldPrefix)->log($this->resultHandler, __METHOD__);
        if ($countsResult->isFailure()) {
            return $countsResult;
        }

        $sampled = 0;
        $matches = 0;
        $misses = [];
        $caseProbe = null;
        if ($reachable && $covered !== []) {
            $perPath = max(1, min(self::SAMPLE_PER_PATH, intdiv($sampleTotal, count($covered))));
            foreach ($covered as $libraryPath) {
                $sampleResult = $this->repository->sampleLiveFiles($libraryPath, $perPath)->log($this->resultHandler, __METHOD__);
                if ($sampleResult->isFailure()) {
                    return $sampleResult;
                }
                foreach ($sampleResult->getValue() as $file) {
                    $target = $move->rewrite($file['path']) ?? $file['path'];
                    $sampled++;
                    if ($this->fileCheck->matches($target, $file['size'], $file['mtime'])) {
                        $matches++;
                        $caseProbe ??= $this->fileCheck->namesIgnoreCase($target);
                        continue;
                    }
                    if (count($misses) < self::LISTED_MISSES) {
                        $misses[] = $target;
                    }
                }
            }
            if ($sampled > 0 && $matches * 100 < $sampled * self::SAMPLE_MATCH_PERCENT) {
                $refusals[] = sprintf(
                    '%s of %s sampled files are at the new location with the size and modified time the index holds, and the move needs %d percent.',
                    CountFormatter::format($matches),
                    CountFormatter::format($sampled),
                    self::SAMPLE_MATCH_PERCENT,
                );
            }
        }

        $hazardsResult = $this->hazards($move, $caseProbe === true);
        if ($hazardsResult->isFailure()) {
            return $hazardsResult;
        }
        $hazards = $hazardsResult->getValue();
        $patternsResult = $this->repository->patternsNaming($move)->log($this->resultHandler, __METHOD__);
        if ($patternsResult->isFailure()) {
            return $patternsResult;
        }
        $patterns = $patternsResult->getValue();
        if ($patterns !== []) {
            $hazards[] = sprintf(
                '%s %s %s and %s as written, such as %s. Edit %s after the move.',
                CountFormatter::withNoun(count($patterns), 'saved path pattern', 'saved path patterns'),
                count($patterns) === 1 ? 'names' : 'name',
                $move->oldPrefix,
                count($patterns) === 1 ? 'stays' : 'stay',
                $patterns[0],
                count($patterns) === 1 ? 'it' : 'them',
            );
        }

        $boundary = AppFileBoundary::folderRefusal($move->newPrefix, $this->config);
        if ($boundary !== null) {
            $refusals[] = $boundary;
        }

        $documentResult = $this->configJsonStore->read($this->config->getConfigJsonPath())->log($this->resultHandler, __METHOD__);
        if ($documentResult->isFailure()) {
            return $documentResult;
        }
        $configChanges = MediaLocationConfigRewrite::apply($documentResult->getValue(), $move);
        // A refusal here is the preview's answer, so it is logged as one and not as a warning.
        $validResult = $this->configJsonStore->validate($configChanges->document)
            ->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
        if ($validResult->isFailure()) {
            $refusals[] = sprintf('config.json would be refused after the move: %s', $validResult->getMessage());
        }
        $changes = $configChanges->changes;
        $tokensResult = $this->repository->movedTokenMappings($move)->log($this->resultHandler, __METHOD__);
        if ($tokensResult->isFailure()) {
            return $tokensResult;
        }
        array_push($changes, ...$tokensResult->getValue()['changes']);

        return Result::successWithObject(
            new MediaLocationMovePreview($move, $covered, $countsResult->getValue(), $sampled, $matches, $misses, $refusals, $hazards, $changes, $configChanges->disabledConnections),
            'Media location move previewed.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs the move when its preview has no refusal, and returns the preview it ran on and
     * the rows changed per store. `$jobId` is the move's own job, whose task's queued jobs
     * keep the location they name.
     *
     * @return Result<array{preview: MediaLocationMovePreview, rows: array<string, int>, settings: int}>
     */
    public function move(MediaLocationMove $move, ?int $jobId = null): Result
    {
        // The move stamps the config.json it writes, so an edit no sync has read is read first.
        $this->libraryConfigSyncService->syncFromConfigIfNeeded()->log($this->resultHandler, __METHOD__);
        $previewResult = $this->preview($move);
        if ($previewResult->isFailure()) {
            return $previewResult;
        }
        $preview = $previewResult->getValue();
        if (!$preview->canRun()) {
            return Result::invalidArgumentFailure(implode(' ', $preview->refusals), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $configPath = $this->config->getConfigJsonPath();
        $originalResult = $this->configJsonStore->read($configPath)->log($this->resultHandler, __METHOD__);
        if ($originalResult->isFailure()) {
            return $originalResult;
        }
        $original = $originalResult->getValue();

        $journalResult = $this->journal->begin($original)->log($this->resultHandler, __METHOD__);
        if ($journalResult->isFailure()) {
            return $journalResult;
        }

        $configWritten = false;
        $written = $this->transactionRunner->runSavepoint(function () use ($move, $jobId, $configPath, &$configWritten): Result {
            $rowsResult = $this->repository->rewrite($move, $jobId)->log($this->resultHandler, __METHOD__);
            if ($rowsResult->isFailure()) {
                return $rowsResult;
            }
            $settingsResult = $this->rewriteAppSettings($move);
            if ($settingsResult->isFailure()) {
                return $settingsResult;
            }
            $mutateResult = $this->configJsonStore->mutate(
                $configPath,
                static fn(array $document): array => MediaLocationConfigRewrite::apply($document, $move)->document,
            )->log($this->resultHandler, __METHOD__);
            if ($mutateResult->isFailure()) {
                return $mutateResult;
            }
            $configWritten = true;
            $stampResult = $this->libraryConfigSyncService->stampConfigSignature(self::SYNC_DIRECTION)->log($this->resultHandler, __METHOD__);
            if ($stampResult->isFailure()) {
                return $stampResult;
            }

            return Result::successWithArray(
                ['rows' => $rowsResult->getValue(), 'settings' => $settingsResult->getValue()],
                'Stored paths, settings, and config.json moved.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }, __METHOD__)->log($this->resultHandler, __METHOD__);

        if ($written->isFailure()) {
            $this->journal->end(keep: $configWritten && !$this->restoreConfig($configPath, $original));

            return $written;
        }
        $this->journal->end();

        foreach ([CacheNamespace::LIBRARY_PATHS, CacheNamespace::LIBRARY_NAME_MAP, CacheNamespace::CONFIG_LIBRARIES, CacheNamespace::CONFIG_CONNECTIONS, CacheNamespace::DIRECTORY_WRITE_PROBES, CacheNamespace::STYLE_PRESETS] as $namespace) {
            $this->versionedCache->bump($namespace)->log($this->resultHandler, __METHOD__);
        }

        $report = $written->getValue();

        return Result::successWithArray(
            ['preview' => $preview, 'rows' => $report['rows'], 'settings' => $report['settings']],
            sprintf('Moved the media location from %s to %s.', $move->oldPrefix, $move->newPrefix),
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The hazard sentences for a move: names the new filesystem cannot hold as they are.
     *
     * @return Result<list<string>>
     */
    private function hazards(MediaLocationMove $move, bool $namesIgnoreCase): Result
    {
        if (!$move->targetsWindows() && !$namesIgnoreCase) {
            return Result::successWithArray([], 'No hazards apply.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $countsResult = $this->repository->windowsHazards($move, $namesIgnoreCase)->log($this->resultHandler, __METHOD__);
        if ($countsResult->isFailure()) {
            return $countsResult;
        }
        $counts = $countsResult->getValue();

        $hazards = [];
        if ($counts['case_pairs'] > 0) {
            $hazards[] = sprintf('%s at the new location %s from another only in case. Names there ignore case, so one of each cannot be opened.', CountFormatter::withNoun($counts['case_pairs'], 'path', 'paths'), $counts['case_pairs'] === 1 ? 'differs' : 'differ');
        }
        if ($move->targetsWindows() && $counts['long_paths'] > 0) {
            $hazards[] = sprintf('%s %s %d characters or more after the move, the longest %d. Windows tools that lack long path support cannot open them.', CountFormatter::withNoun($counts['long_paths'], 'path', 'paths'), $counts['long_paths'] === 1 ? 'reaches' : 'reach', 260, $counts['longest']);
        }
        if ($move->targetsWindows() && $counts['reserved_names'] > 0) {
            $hazards[] = sprintf('%s %s a character Windows does not allow in a name, such as a colon.', CountFormatter::withNoun($counts['reserved_names'], 'path', 'paths'), $counts['reserved_names'] === 1 ? 'holds' : 'hold');
        }

        return Result::successWithArray($hazards, 'Hazards counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Rewrites every app setting whose value names a path the move covers, as a plain value
     * or inside its JSON, and returns how many changed.
     *
     * @return Result<int>
     */
    private function rewriteAppSettings(MediaLocationMove $move): Result
    {
        $rowsResult = $this->appSettingsRepository->listRaw()->log($this->resultHandler, __METHOD__);
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $changed = 0;
        foreach ($rowsResult->getValue() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = is_string($row['key'] ?? null) ? $row['key'] : '';
            $value = is_string($row['value'] ?? null) ? $row['value'] : '';
            $movedResult = $this->movedSettingValue($value, $move)->log($this->resultHandler, __METHOD__);
            if ($movedResult->isFailure()) {
                return $movedResult;
            }
            $moved = $movedResult->getValue();
            if ($key === '' || $moved === '') {
                continue;
            }
            $writeResult = $this->appSettingsRepository->upsertRaw($key, $moved)->log($this->resultHandler, __METHOD__);
            if ($writeResult->isFailure()) {
                return $writeResult;
            }
            $changed++;
        }

        return Result::successWithInt($changed, 'Settings moved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A setting value with its covered paths moved, or '' when it names none.
     *
     * @return Result<string>
     */
    private function movedSettingValue(string $value, MediaLocationMove $move): Result
    {
        if (PathNormalizer::isAbsolute($value)) {
            return Result::successWithString($move->rewriteStored($value) ?? '', 'Setting value moved.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (!str_starts_with(ltrim($value), '[') && !str_starts_with(ltrim($value), '{')) {
            return Result::successWithString('', 'The setting names no path.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return MediaLocationMoveRepository::movedDocument($value, $move);
    }

    /**
     * Writes config.json back as it was before a move whose database half then failed, so a
     * reported failure means nothing changed. False leaves the move's record for the next
     * config sync to put it back.
     *
     * @param array<string, mixed> $original
     */
    private function restoreConfig(string $configPath, array $original): bool
    {
        $restored = $this->configJsonStore->mutate($configPath, static fn(array $document): array => $original)
            ->log($this->resultHandler, __METHOD__);
        if ($restored->isFailure()) {
            $this->logger->error(sprintf(
                'The media location move failed after config.json was written, and config.json could not be put back: %s. config.json names the new location and the database the old one until the next config sync puts it back.',
                $restored->getMessage(),
            ), LogCategory::forClass(self::class));

            return false;
        }

        return true;
    }
}
