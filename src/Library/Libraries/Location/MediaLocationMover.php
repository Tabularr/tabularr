<?php

declare(strict_types=1);

namespace App\Library\Libraries\Location;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Writing\ConfigJsonStore;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\StoredLibrariesAndConnections;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Files\AppFileBoundary;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\TitleMerge;
use App\Library\TitleHistory\TitleChangeCause;

/**
 * Moves every stored path from one media location to another in place, so a library that
 * moved, or a database copied to a machine that reaches the files by another path, keeps
 * its rows, ids and side tables and needs no rescan.
 *
 * {@see preview()} reads and refuses. {@see move()} repeats the preview, then rewrites the
 * database, which holds the libraries, the connections, and the app settings, and the folders
 * and mounts in config.json in one transaction, so a failure anywhere leaves both as they
 * were. {@see MediaLocationMoveJournal} covers a process that dies between the config.json
 * write and the commit. docs/PATHS.md "Change Media Location" is the design.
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

    /** The app setting that holds the ID of the last move whose transaction committed. */
    public const string COMMITTED_KEY = 'media_location.committed_move';

    private readonly SqliteTransactionRunner $transactionRunner;

    public function __construct(
        private readonly MediaLocationMoveRepository $repository,
        private readonly MediaLocationMoveJournal    $journal,
        private readonly MediaLocationFileCheck      $fileCheck,
        private readonly AppSettingsRepository       $appSettingsRepository,
        private readonly ConfigJsonStore             $configJsonStore,
        private readonly Config                      $config,
        private readonly StoredLibrariesAndConnections $stored,
        private readonly ConnectionRepository        $connectionRepository,
        private readonly LibrariesAndConnectionsCopy $copy,
        private readonly VersionedCache              $versionedCache,
        private readonly ResultHandler               $resultHandler,
        private readonly LoggerInterface             $logger,
        MainDatabase                                 $mainDatabase,
        SqliteRunnerFactory                          $sqliteRunnerFactory,
        private readonly TitleMerge                  $titleMerge,
    ) {
        $this->transactionRunner = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $this->logger);
    }

    /**
     * Has each title at the new location that holds no live file join the title that moves to its
     * folder, as a merge of a title whose files moved does, so the folder is free for that title and
     * Split Apart can take the joined title back. A merge commits on its own, because it opens its own
     * transaction, so a move that fails afterwards leaves the joined titles merged, which Split Apart
     * undoes and the next try of the move needs anyway.
     *
     * @return Result<int> How many titles joined.
     */
    private function joinTitlesWithoutAFile(MediaLocationMove $move, ?int $jobId): Result
    {
        $standing = $this->repository->standingAtALocation($move->newPrefix, $move->oldPrefix, 0)->log($this->resultHandler, __METHOD__);
        if ($standing->isFailure()) {
            return $standing;
        }
        $cause = $jobId !== null && $jobId > 0 ? TitleChangeCause::task($jobId) : TitleChangeCause::tabularr();
        $joined = 0;
        foreach ($standing->getValue()['joins'] as $titleId => $keptId) {
            $merged = $this->titleMerge->merge($titleId, $keptId, $cause, TitleMerge::EVIDENCE_LOCATION, DbClock::now())->log($this->resultHandler, __METHOD__);
            if ($merged->isFailure()) {
                return $merged;
            }
            $joined++;
        }

        return Result::successWithInt($joined, '', LogLevel::Debug);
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
                NameMark::fromStars("%s also holds %s of other libraries, such as %s. Change each library's location on its own, or use *Change Location for All Libraries*."),
                $move->oldPrefix,
                CountFormatter::withNoun(count($otherLibraries), 'library path', 'library paths'),
                implode(', ', array_slice($otherLibraries, 0, self::LISTED_CONFLICTS)),
            );
        }
        if ($covered === [] && $refusals === []) {
            $refusals[] = sprintf('No library path is at or under %s.', $move->oldPrefix);
        }

        $standingResult = $this->repository->standingAtALocation($move->newPrefix, $move->oldPrefix, self::LISTED_CONFLICTS)->log($this->resultHandler, __METHOD__);
        if ($standingResult->isFailure()) {
            return $standingResult;
        }
        $standing = $standingResult->getValue();
        if ($standing['live_files'] > 0 || $standing['titles'] > 0 || $standing['library_paths'] > 0) {
            $refusals[] = sprintf(
                '%s already holds %s, %s, and %s in the index, such as %s, so the move would leave two rows for one file.',
                $move->newPrefix,
                CountFormatter::withNoun($standing['live_files'], 'file', 'files'),
                CountFormatter::withNoun($standing['titles'], 'title', 'titles'),
                CountFormatter::withNoun($standing['library_paths'], 'library path', 'library paths'),
                implode(', ', $standing['examples']),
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

        $documentResult = $this->settingsDocument();
        if ($documentResult->isFailure()) {
            return $documentResult;
        }
        $configChanges = MediaLocationConfigRewrite::apply($documentResult->getValue(), $move);
        // A refusal here is the preview's answer, so it is logged as one and not as a warning.
        $validResult = $this->configJsonStore->validate($configChanges->document)
            ->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
        if ($validResult->isFailure()) {
            $refusals[] = sprintf('The libraries and the connections would be refused after the move: %s', $validResult->getMessage());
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
        $previewResult = $this->preview($move);
        if ($previewResult->isFailure()) {
            return $previewResult;
        }
        $preview = $previewResult->getValue();
        if (!$preview->canRun()) {
            return Result::invalidArgumentFailure(implode(' ', $preview->refusals), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $joined = $this->joinTitlesWithoutAFile($move, $jobId);
        if ($joined->isFailure()) {
            return $joined;
        }

        $configPath = $this->config->getConfigJsonPath();
        $originalResult = $this->configJsonStore->read($configPath)->log($this->resultHandler, __METHOD__);
        if ($originalResult->isFailure()) {
            return $originalResult;
        }
        $original = $originalResult->getValue();

        $moveId = bin2hex(random_bytes(16));
        $journalResult = $this->journal->begin($original, $moveId)->log($this->resultHandler, __METHOD__);
        if ($journalResult->isFailure()) {
            return $journalResult;
        }

        $configWritten = false;
        $written = $this->transactionRunner->runSavepoint(function () use ($move, $jobId, $configPath, $moveId, &$configWritten): Result {
            // The mappings are read against the library paths as they were, so they move first.
            $mappingsResult = $this->moveConnectionMappings($move);
            if ($mappingsResult->isFailure()) {
                return $mappingsResult;
            }
            $rowsResult = $this->repository->rewrite($move, $jobId)->log($this->resultHandler, __METHOD__);
            if ($rowsResult->isFailure()) {
                return $rowsResult;
            }
            $settingsResult = $this->rewriteAppSettings($move);
            if ($settingsResult->isFailure()) {
                return $settingsResult;
            }
            $committedResult = $this->appSettingsRepository->upsertRaw(self::COMMITTED_KEY, $moveId)->log($this->resultHandler, __METHOD__);
            if ($committedResult->isFailure()) {
                return $committedResult;
            }
            $mutateResult = $this->configJsonStore->mutate(
                $configPath,
                static fn(array $document): array => self::withBlocksOf($document, MediaLocationConfigRewrite::apply($document, $move)->document),
            )->log($this->resultHandler, __METHOD__);
            if ($mutateResult->isFailure()) {
                return $mutateResult;
            }
            $configWritten = true;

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
        $this->copy->write()->log($this->resultHandler, __METHOD__);

        $report = $written->getValue();

        return Result::successWithArray(
            ['preview' => $preview, 'rows' => $report['rows'], 'settings' => $report['settings']],
            sprintf('Moved the media location from %s to %s.', $move->oldPrefix, $move->newPrefix),
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Makes config.json agree with the database after a move that stopped before it finished,
     * and answers whether a move is running now. A database that holds the move's ID
     * committed it, and any other means the database still names the old location, so
     * config.json goes back to what it was before the move.
     *
     * @return Result<bool>
     */
    public function settleInterrupted(): Result
    {
        return $this->journal->settleInterrupted(function (array $original, string $moveId): Result {
            $committed = $this->appSettingsRepository->getByKey(self::COMMITTED_KEY)->log($this->resultHandler, __METHOD__);
            if ($committed->isFailure()) {
                return $committed;
            }
            if (($committed->getValue()['value'] ?? null) === $moveId) {
                return Result::noOp('The interrupted media location move had committed.', LogLevel::Debug)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $restored = $this->configJsonStore->mutate($this->config->getConfigJsonPath(), static fn(array $document): array => self::withBlocksOf($document, $original))
                ->log($this->resultHandler, __METHOD__);
            if ($restored->isFailure()) {
                return $restored;
            }
            $this->logger->warning(
                'A media location move stopped before its database changes were saved, so config.json was put back as it was before the move.',
                LogCategory::forClass(self::class),
            );

            return Result::success('config.json restored after an interrupted media location move.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        });
    }

    /**
     * config.json with the libraries and the connections the database holds in place of any it
     * names, which is the document {@see MediaLocationConfigRewrite} moves.
     *
     * @return Result<array<string, mixed>>
     */
    private function settingsDocument(): Result
    {
        $documentResult = $this->configJsonStore->read($this->config->getConfigJsonPath())->log($this->resultHandler, __METHOD__);
        if ($documentResult->isFailure()) {
            return $documentResult;
        }
        $storedResult = $this->stored->document()->log($this->resultHandler, __METHOD__);
        if ($storedResult->isFailure()) {
            return $storedResult;
        }

        return Result::successWithArray(
            array_merge($documentResult->getValue(), $storedResult->getValue()),
            'Settings read for the move.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Moves the path mappings of every connection the move changes, in the database.
     *
     * @return Result<int> how many connections changed
     */
    private function moveConnectionMappings(MediaLocationMove $move): Result
    {
        $documentResult = $this->settingsDocument();
        if ($documentResult->isFailure()) {
            return $documentResult;
        }
        $before = $documentResult->getValue();
        $after = MediaLocationConfigRewrite::apply($before, $move)->document;
        $changed = 0;
        $previousConnections = is_array($before['connections'] ?? null) ? $before['connections'] : [];
        foreach ((array) ($after['connections'] ?? []) as $key => $connection) {
            $previous = $previousConnections[$key] ?? null;
            $mappings = ConfigNormalizer::normalizePathMappings(is_array($connection) ? ($connection['path_mappings'] ?? []) : []);
            if ($mappings === ConfigNormalizer::normalizePathMappings(is_array($previous) ? ($previous['path_mappings'] ?? []) : [])) {
                continue;
            }
            $saved = $this->connectionRepository->replacePathMappings((string) $key, $mappings)->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return $saved;
            }
            $changed++;
        }

        return Result::successWithInt($changed, 'Connection path mappings moved.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * `$edited` with the libraries and the connections `$document` names, and none it does not,
     * because config.json holds them only until a start moves them into the database.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $edited
     * @return array<string, mixed>
     */
    private static function withBlocksOf(array $document, array $edited): array
    {
        foreach (['libraries', 'connections'] as $block) {
            if (array_key_exists($block, $document)) {
                $edited[$block] = $document[$block];
            } else {
                unset($edited[$block]);
            }
        }

        return $edited;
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
     * start to put it back.
     *
     * @param array<string, mixed> $original
     */
    private function restoreConfig(string $configPath, array $original): bool
    {
        $restored = $this->configJsonStore->mutate($configPath, static fn(array $document): array => $original)
            ->log($this->resultHandler, __METHOD__);
        if ($restored->isFailure()) {
            $this->logger->error(sprintf(
                'The media location move failed after config.json was written, and config.json could not be put back: %s. config.json names the new location and the database the old one until the next start puts it back.',
                $restored->getMessage(),
            ), LogCategory::forClass(self::class));

            return false;
        }

        return true;
    }
}
