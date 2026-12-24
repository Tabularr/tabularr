<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp\Minus as AssignMinus;
use PhpParser\Node\Expr\BinaryOp\Minus;
use PhpParser\Node\Expr\Cast;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\PrettyPrinter\Standard;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Rejects wall-clock subtraction outside the documented shared timestamp cases.
 *
 * @implements Rule<Node>
 */
final class WallClockElapsedRule implements Rule
{
    public const string MESSAGE = 'Measure elapsed time with MonotonicClock, or hrtime() in a static utility. '
        . 'Shared wall-clock timestamps require a reasoned allowlist entry.';

    /** @var array<string, array<string, string>> */
    public const array WALL_CLOCK_CASES = [
        'Backup/Recovery/BackgroundRestore.php' => [
            'time() - $snapshot->startedAt' => 'A page reads when the restore process of another process started, which the record keeps as a calendar moment.',
        ],
        'Backup/BackupService.php' => [
            'time() - SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS' => 'Backup scratch files survive the process and expire by filesystem timestamps.',
        ],
        'Backup/BackupWorkingFolder.php' => [
            'time() - SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS' => 'A stopped backup\'s run folder outlives its process and expires by filesystem timestamps.',
        ],
        'Backup/StoppedBackups.php' => [
            'time() - SettingsRegistry::ENDED_BACKUP_ROW_SECONDS' => 'A stopped or failed backup\'s row is removed a day after it ended, which its row keeps as a calendar moment.',
        ],
        'Connections/Servarr/Resolution/LidarrArtistResolver.php' => [
            'time() - SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_TTL_DAYS * 86400' => 'Artist folder TTL cutoffs compare with persisted database timestamps.',
            'time() - SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_TTL_DAYS * 2 * 86400' => 'Artist folder TTL cutoffs compare with persisted database timestamps.',
        ],
        'Connections/Servarr/Services/ServarrHistoryLookup.php' => [
            'time() - SettingsRegistry::SERVARR_HISTORY_LOOKUP_SECONDS' => 'The history read asks for the records a media manager dated after a calendar moment.',
        ],
        'Connections/Servarr/Updates/LidarrUpdateProcessor.php' => [
            'time() - SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_TTL_DAYS * 86400' => 'Artist folder TTL cutoffs compare with persisted database timestamps.',
        ],
        'Core/Database/DatabaseCompaction.php' => [
            'time() - $touched' => 'The compacting process writes when it began and ended as its lock file\'s modification time, which other processes read.',
        ],
        'Core/Database/Migration/MigrationCoordinator.php' => [
            'time() - $snapshot->updatedAt' => 'The migration runner writes updatedAt for other processes to read.',
        ],
        'Core/Diagnostics/AppProcessTableCache.php' => [
            '$now - Cast::toInt($decoded[\'taken_at\'] ?? 0)' => 'Process table snapshots persist their capture timestamp for other workers.',
            '$now - self::ABANDONED_TEMPORARY_SECONDS' => 'Abandoned cache writes expire by filesystem modification times shared across workers.',
        ],
        'Core/Files/DirectoryWriteProbe.php' => [
            'time() - self::LEFT_BEHIND_SECONDS' => 'A killed probe\'s file is aged by its modification time, written by another process.',
        ],
        'Core/Lifecycle/ServerProcessMemo.php' => [
            'time() - self::STALE_SECONDS' => 'A stopped server\'s file is aged by its modification time, written by another process.',
        ],
        'Core/Files/OrphanedOutputTempSweeper.php' => [
            'time() - SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS' => 'Orphaned output files expire by modification times written by other processes.',
        ],
        'Core/Process/ProgramReplacement.php' => [
            'time() - (int) $parts[1]' => 'A package\'s script writes the calendar moment at which it began to replace the program.',
        ],
        'Core/Logging/LiveLogSink.php' => [
            'time() - $touched' => 'Live log files and viewer watch markers are shared between processes.',
            'time() - SettingsRegistry::LIVE_LOG_STALE_SECONDS' => 'Live log files and viewer watch markers are shared between processes.',
        ],
        'Core/Process/ProcessLeaseRepository.php' => [
            'time() - max(1, $staleSeconds)' => 'Lease stale cutoffs compare with heartbeats persisted by other processes.',
        ],
        'Core/Process/ProcessLeaseStatus.php' => [
            'time() - $ts' => 'Lease age compares with a persisted heartbeat from another process.',
        ],
        'Core/Utils/DateFormatter.php' => [
            'time() - $ts' => 'Relative date display compares with a stored or external calendar timestamp.',
        ],
        'ImageCache/ArtworkCacheStore.php' => [
            'time() - $mtime' => 'The cache survives requests and expires by filesystem modification time.',
            '$now - max(0, self::lifetimeOf($key) - $askAgainSeconds)' => 'When a source is asked again is written as the file modification time, shared across processes.',
            '$now - max(0, SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS - $askAgainSeconds)' => 'When a miss no source answered is asked about again is written as the file modification time, shared across processes.',
            '$now - $looked' => 'The last look at an image is its access time on disk, shared across processes.',
        ],
        'ImageCache/IconCacheStore.php' => [
            'time() - $mtime' => 'The cache survives requests and expires by filesystem modification time.',
            '$now - $mtime' => 'The cache sweeper compares with filesystem modification times shared across processes.',
        ],
        'Library/Cleanup/MissingFilesGuard.php' => [
            '$now - SettingsRegistry::BULK_DELETE_GUARD_WINDOW_SECONDS' => 'The window compares with deletion times other scans persisted.',
        ],
        'Library/FileUse/Probes/MtimeRecencyProbe.php' => [
            'time() - $mtime' => 'File recency compares with an external filesystem modification time.',
        ],
        'Tasks/User/Manage/RemoveEmptyTitleFolders.php' => [
            'time() - $mtime' => 'A folder\'s recency compares with its filesystem modification time, written by the program that put a file in it.',
        ],
        'Library/Statistics/LibraryAddedDates.php' => [
            'time() - self::RECENT_DAYS * 86400' => 'The recently added window compares with added dates the sources persisted.',
        ],
        'Library/Statistics/LibraryStatisticsCache.php' => [
            'time() - (int) strtotime($computedAt)' => 'The statistics cache carries a persisted computed_at timestamp.',
        ],
        'MediaProcessing/Pipeline/Services/MatroskaHeaderKeeper.php' => [
            'time() - $written' => 'The age of a kept header and of its video compares with their modification times, which another process wrote.',
        ],
        'MediaProcessing/Pipeline/Services/StoppedMkvEditsDuty.php' => [
            'time() - SettingsRegistry::STOPPED_MKV_EDIT_FORGET_SECONDS' => 'A kept header is aged by its modification time, written by the process whose edit was stopped.',
            'time() - $file->writtenAt()' => 'A kept header is aged by its modification time, written by the process whose edit was stopped.',
            'time() - $written' => 'The age of a video compares with its modification time, which the mkvpropedit of a killed worker writes.',
        ],
        'MediaServer/Notify/RemovalLedgers.php' => [
            'time() - $touched' => 'Ledger files coordinate a stopped run with another process by filesystem modification time.',
        ],
        'Library/Artwork/PosterSavesOwed.php' => [
            'time() - $touched' => 'Ledger files coordinate a scan with the background runner that saves the posters by filesystem modification time.',
        ],
        'MediaServer/NfoReads/NfoReadLedgers.php' => [
            'time() - $touched' => 'Ledger files coordinate a run with the background runner that asks the media servers by filesystem modification time.',
        ],
        'MediaServer/WatchHistory/PutBack/WatchPutBackLedgers.php' => [
            'time() - $touched' => 'Ledger files coordinate a run with the task that puts watch history back by filesystem modification time.',
        ],
        'MediaServer/Sync/MediaServerOwedReads.php' => [
            '$now - $owedAt' => 'An owed read compares its age with the owed_at an earlier scan wrote.',
        ],
        'MediaProcessing/Subtitles/Extraction/EmbeddedText/EmbeddedTextCache.php' => [
            '$now - $failure[\'failed_at\']' => 'Failure markers persist across subtitle worker processes.',
            '$now - $request[\'requested_at\']' => 'Request markers coordinate extraction with another process.',
        ],
        'MediaProcessing/Subtitles/Extraction/EmbeddedText/EmbeddedTextCachePruner.php' => [
            '$now - $used' => 'Cache entries expire by last-used filesystem timestamps shared across processes.',
        ],
        'MediaProcessing/Subtitles/Extraction/EmbeddedText/ImageTracks.php' => [
            '$now - $failure[\'failed_at\']' => 'Failure markers persist across subtitle worker processes.',
            '$now - $request[\'requested_at\']' => 'Request markers coordinate extraction with another process.',
        ],
        'MediaProcessing/Subtitles/Extraction/EmbeddedText/EmbeddedTextExtractionQueue.php' => [
            'time() - $reserved' => 'Reservation files coordinate subtitle workers across processes.',
        ],
        'MediaProcessing/Subtitles/Received/ReceivedSubtitleStaging.php' => [
            'time() - SettingsRegistry::SUBTITLE_RECEIVED_MAX_AGE_SECONDS' => 'Received subtitle manifests persist their creation timestamp across requests.',
        ],
        'MetadataProvider/Health/MetadataProviderPassHealthCheck.php' => [
            'time() - SettingsRegistry::METADATA_PROVIDER_PASS_WARNING_HOURS * 3600' => 'The warning window compares with pass end times other processes persist.',
        ],
        'Realtime/Mercure/MercureJwtSigner.php' => [
            '$now - self::NOT_BEFORE_SKEW_SECONDS' => 'The JWT not-before claim is a Unix timestamp validated by the Mercure hub.',
        ],
        'Scheduling/IdleMemoryReleaser.php' => [
            'time() - $lastActivityAt' => 'The activity stamp is written by web workers and read by the background runner.',
        ],
        'Scheduling/RunnerMemoryReleaseDuty.php' => [
            'time() - $activityAt' => 'The activity stamp is written by web workers and read by the background runner.',
        ],
        'Streaming/HlsIdleSessionDuty.php' => [
            'time() - SettingsRegistry::HLS_IDLE_SECONDS' => 'A session is idle by the modification time web workers give its marker when a player asks for it.',
        ],
        'Streaming/HlsOutputDuty.php' => [
            'time() - SettingsRegistry::HLS_OUTPUT_QUIET_SECONDS' => 'A stream directory is quiet by the modification times ffmpeg gives its files.',
        ],
        'Tasks/Execution/QueuedJobGate.php' => [
            'time() - SettingsRegistry::QUEUE_TURN_YIELD_SECONDS' => 'How long a run has been at work compares with the start its worker persisted.',
        ],
        'Tasks/Execution/TaskStallDuty.php' => [
            'time() - (int) ceil(SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS)' => 'The stall backstop compares with job activity persisted by task workers.',
        ],
        'Tasks/Housekeeping/HlsSessionSweeper.php' => [
            'time() - SettingsRegistry::HLS_SESSION_SWEEP_MIN_AGE_SECONDS' => 'HLS sessions expire by modification times shared with streaming workers.',
        ],
        'Tasks/Housekeeping/JobsPruner.php' => [
            'time() - $ageDays * 86400' => 'Job history retention compares with persisted calendar timestamps.',
        ],
        'Tasks/Housekeeping/TaskHistoryPruner.php' => [
            '$now - $ageDays * 86400' => 'Edit Tracks remembers the tracks it left with the time of the last run that found them, persisted in runtime.db by earlier runs.',
        ],
        'Tasks/Housekeeping/LogFilePruner.php' => [
            'time() - $retentionDays * 86400' => 'Log retention compares with filesystem timestamps from earlier processes.',
        ],
        'Tasks/Housekeeping/RuntimeLogCapper.php' => [
            'time() - SettingsRegistry::WORKER_BOOTSTRAP_LOG_TTL_SECONDS' => 'Worker bootstrap logs expire by filesystem modification time.',
        ],
        'Tasks/Housekeeping/TempDirectorySweeper.php' => [
            'time() - SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS' => 'Temporary files and directory probes carry persisted filesystem or database timestamps.',
        ],
        'Tasks/Housekeeping/TrashRetentionSweeper.php' => [
            'time() - $retentionDays * 86400' => 'Trash retention compares with deletion timestamps persisted in the database.',
        ],
        'Tasks/Jobs/RunWorkerLiveness.php' => [
            '$now - $updatedAtTs' => 'The worker startup grace compares with updated_at persisted by another process.',
        ],
        'Web/Query/KeptFolderViews.php' => [
            '$readAt - 86400' => 'A kept Folder view stores when a page last read it, and the pruning of every process compares that time.',
            'time() - self::BUILD_READ_WITHIN_SECONDS' => 'A page stores when it read a Folder view, and the task run of another process compares that time.',
        ],
        'Web/Query/KeptFlatOrders.php' => [
            '$readAt - 86400' => 'A kept Flat view order stores when a page last read it, and the pruning of every process compares that time.',
        ],
        'Web/Query/PreparedSortFiles.php' => [
            'time() - $written' => 'The values another worker wrote carry the file modification time.',
            'time() - SettingsRegistry::TITLE_VALUES_KEPT_SECONDS' => 'Old files are found by filesystem modification times shared across processes.',
        ],
        'Web/Controllers/FileStreamController.php' => [
            'time() - (int) @filemtime($anchorPath)' => 'The anchor file carries playback activity shared between HLS requests and workers.',
        ],
        'Web/Controllers/TaskPartialsController.php' => [
            'time() - $active' => 'The run\'s last active age compares with file modification times and a row write that the task worker made.',
        ],
        'Web/Security/AuthenticationDisabledHealthCheck.php' => [
            '$now - $dismissedAt' => 'The quiet window compares with a dismissal timestamp persisted across requests.',
        ],
        'Web/Security/MercureSubscriberCookie.php' => [
            'time() - 3600' => 'Cookie deletion requires an expiration date in the browser clock domain.',
        ],
        'Web/Services/TrackEditor/TrackIssueEvaluationService.php' => [
            'time() - $request[\'requested_at\']' => 'The extraction request timestamp is shared with a subtitle worker.',
        ],
        'Web/Views/partials/task-monitor-progress.php' => [
            'time() - $startTs' => 'Progress display compares with the start timestamp persisted by the task worker.',
        ],
    ];

    /** @param array<string, array<string, string>> $wallClockCases Exact expressions and their reasons, keyed by source path. */
    public function __construct(
        private readonly string $sourceDirectory = SourceTree::DIRECTORY,
        private readonly array $wallClockCases = self::WALL_CLOCK_CASES,
    ) {}

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof FunctionLike && !$node instanceof Minus && !$node instanceof Node\Stmt\ClassLike) {
            return [];
        }
        if (SourceTree::pathBelow($scope->getFile(), $this->sourceDirectory) === null) {
            return [];
        }
        if ($node instanceof Node\Stmt\ClassLike) {
            $properties = [];
            foreach ($node->getMethods() as $method) {
                $properties += $this->clockProperties($method->getStmts() ?? [], $scope);
            }
            $errors = [];
            foreach ($node->getMethods() as $method) {
                $aliases = $properties;
                array_push($errors, ...$this->inspect($method->getStmts() ?? [], $aliases, $scope));
            }
            return $errors;
        }
        if ($node instanceof Node\Stmt\ClassMethod) {
            return [];
        }
        if ($node instanceof FunctionLike) {
            $aliases = [];
            return $this->inspect($node->getStmts() ?? [], $aliases, $scope);
        }
        $clock = $this->wallClock(self::uncast($node->left), $scope);
        if ($clock === null) {
            return [];
        }
        return $this->errors($node, $clock . ' - ' . (new Standard())->prettyPrintExpr($node->right), $scope);
    }

    /** Returns the clock spelling used by the expression allowlist. */
    private function wallClock(Node $node, Scope $scope): ?string
    {
        if (!$node instanceof FuncCall || !$node->name instanceof Name || $node->isFirstClassCallable()) {
            return null;
        }
        $name = strtolower($scope->resolveName($node->name));
        if ($name === 'time') {
            return 'time()';
        }
        if ($name === 'microtime' && isset($node->getArgs()[0])
            && $scope->getType($node->getArgs()[0]->value)->isTrue()->yes()
        ) {
            return 'microtime(true)';
        }
        return null;
    }

    /** Tracks local clock assignments without entering nested function scopes.
     * @param array<Node> $nodes
     * @param array<string, true> $aliases
     * @return list<IdentifierRuleError>
     */
    private function inspect(array $nodes, array &$aliases, Scope $scope, bool $trackClockAssignments = true): array
    {
        $errors = [];
        foreach ($nodes as $node) {
            if ($node instanceof Closure || $node instanceof ArrowFunction) {
                $captured = $this->capturedAliases($node, $aliases);
                // PHPStan inspects a closure's own assignments separately from these captured aliases.
                array_push($errors, ...$this->inspect($node->getStmts(), $captured, $scope, false));
                continue;
            }
            if ($node instanceof FunctionLike || $node instanceof Node\Stmt\ClassLike) {
                continue;
            }
            if ($node instanceof Node\Stmt\If_) {
                array_push($errors, ...$this->inspect([$node->cond], $aliases, $scope, $trackClockAssignments));
                $branches = [$node->stmts];
                foreach ($node->elseifs as $elseif) {
                    $branches[] = [$elseif->cond, ...$elseif->stmts];
                }
                $branches[] = $node->else->stmts ?? [];
                $merged = [];
                foreach ($branches as $branch) {
                    $local = $aliases;
                    array_push($errors, ...$this->inspect($branch, $local, $scope, $trackClockAssignments));
                    $merged += $local;
                }
                $aliases = $merged;
                continue;
            }
            if ($node instanceof Assign) {
                array_push($errors, ...$this->inspect([$node->expr], $aliases, $scope, $trackClockAssignments));
                $target = self::aliasName($node->var);
                if ($target !== null) {
                    $value = self::uncast($node->expr);
                    if (($trackClockAssignments && $this->wallClock($value, $scope) !== null) || self::isAlias($value, $aliases)) {
                        $aliases[$target] = true;
                    } else {
                        unset($aliases[$target]);
                    }
                }
                continue;
            }
            foreach ($node->getSubNodeNames() as $name) {
                $children = $node->$name;
                if ($children instanceof Node) {
                    $children = [$children];
                }
                if (!is_array($children)) {
                    continue;
                }
                $children = array_values(array_filter($children, static fn(mixed $child): bool => $child instanceof Node));
                array_push($errors, ...$this->inspect($children, $aliases, $scope, $trackClockAssignments));
            }
            if (($node instanceof Minus && self::isAlias(self::uncast($node->left), $aliases))
                || ($node instanceof AssignMinus && self::isAlias($node->var, $aliases))
            ) {
                array_push($errors, ...$this->errors($node, (new Standard())->prettyPrintExpr($node), $scope));
            }
        }
        return $errors;
    }

    /** Strips the casts around an expression, so `(int) time()` reads as the clock it converts. */
    private static function uncast(Node $node): Node
    {
        while ($node instanceof Cast) {
            $node = $node->expr;
        }
        return $node;
    }

    /** @param array<string, true> $aliases */
    private static function isAlias(Node $node, array $aliases): bool
    {
        $name = self::aliasName($node);
        return $name !== null && isset($aliases[$name]);
    }

    /** Names local variables and properties of the current instance without conflating other objects. */
    private static function aliasName(Node $node): ?string
    {
        if ($node instanceof Variable && is_string($node->name)) {
            return $node->name;
        }
        if ($node instanceof PropertyFetch && $node->var instanceof Variable && $node->var->name === 'this'
            && $node->name instanceof Node\Identifier
        ) {
            return 'this->' . $node->name->toString();
        }
        return null;
    }

    /**
     * Carries explicit closure captures and implicit arrow captures into a separate alias map.
     * @param array<string, true> $aliases
     * @return array<string, true>
     */
    private function capturedAliases(Closure|ArrowFunction $closure, array $aliases): array
    {
        $captured = [];
        foreach ($aliases as $name => $clock) {
            if (str_starts_with($name, 'this->') && !$closure->static) {
                $captured[$name] = $clock;
            }
        }
        if ($closure instanceof Closure) {
            foreach ($closure->uses as $use) {
                $name = self::aliasName($use->var);
                if ($name !== null && isset($aliases[$name])) {
                    $captured[$name] = true;
                }
            }
        } else {
            $captured += $aliases;
        }
        foreach ($closure->getParams() as $param) {
            $name = self::aliasName($param->var);
            if ($name !== null) {
                unset($captured[$name]);
            }
        }
        return $captured;
    }

    /**
     * Collects properties assigned a wall clock in the current class's own methods.
     * @param array<Node> $nodes
     * @return array<string, true>
     */
    private function clockProperties(array $nodes, Scope $scope): array
    {
        $properties = [];
        foreach ($nodes as $node) {
            if ($node instanceof FunctionLike || $node instanceof Node\Stmt\ClassLike) {
                continue;
            }
            if ($node instanceof Assign && $node->var instanceof PropertyFetch
                && $this->wallClock(self::uncast($node->expr), $scope) !== null
            ) {
                $name = self::aliasName($node->var);
                if ($name !== null) {
                    $properties[$name] = true;
                }
            }
            foreach ($node->getSubNodeNames() as $name) {
                $children = $node->$name;
                if ($children instanceof Node) {
                    $children = [$children];
                }
                if (is_array($children)) {
                    $children = array_values(array_filter($children, static fn(mixed $child): bool => $child instanceof Node));
                    $properties += $this->clockProperties($children, $scope);
                }
            }
        }
        return $properties;
    }

    /** @return list<IdentifierRuleError> */
    private function errors(Minus|AssignMinus $node, string $expression, Scope $scope): array
    {
        $path = SourceTree::pathBelow($scope->getFile(), $this->sourceDirectory);
        $expression = str_replace(['\\App\\Config\\SettingsRegistry::', 'App\\Config\\SettingsRegistry::'], 'SettingsRegistry::', $expression);
        if ($path === null || isset($this->wallClockCases[$path][$expression])) {
            return [];
        }
        return [RuleErrorBuilder::message(self::MESSAGE)
            ->identifier('clock.wallElapsed')
            ->line($node->getStartLine())
            ->build()];
    }
}
