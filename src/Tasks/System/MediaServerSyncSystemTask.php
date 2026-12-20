<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\MediaServerSyncOption;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\ChangedRows;
use App\Library\TitleTags\Sync\TagSyncTrigger;
use App\Library\TitleTags\TitleTagInboundSync;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRegistry;
use Override;
use Throwable;

/**
 * Runs a full metadata sync across every enabled connection of one media server type, the
 * type its task definition names. All the work lives behind {@see MediaServerSync}, including API
 * paging, satellite upserts, the stale sweep and the precedence merge, and this runner reports
 * a summary line, which is the thin-task rule.
 *
 * The task registry registers it once per media server type, under the type descriptor's
 * `syncTaskKey`. Each type keeps its own task, because the user schedules, times out and reads
 * results for each server independently. The type's descriptor declares the options its
 * adapter reads, such as Plex's file checks.
 *
 * `syncAll()` bypasses the plain-scan freshness gate, because this is an explicit full sync.
 * It walks every in-scope library regardless of watermark, and the gate applies to the library
 * scanner's gap-fill pass alone. See docs/MEDIA_SERVERS.md "How the app reads a server".
 */
#[ReadsConnections]
final class MediaServerSyncSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly MediaServerSync $mediaServerSync,
        private readonly LoggerInterface $logger,
        private readonly TagSyncTrigger $tagSyncTrigger,
        private readonly ResultHandler $resultHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly EpisodeMismatchNotifier $episodeMismatch,
        private readonly ChangedRowsAnnouncer $announcer,
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly ConnectionReach $reach,
        private readonly ?TitleTagInboundSync $titleTagIntegrationSync = null,
    ) {}

    /** The media server type the Sync task with this key serves, or null when it serves none. */
    private function typeFor(string $taskKey): ?string
    {
        return $this->taskRegistry->get($taskKey)?->getMediaServerType();
    }

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        if ($this->typeFor($context->getTaskKey()) === null) {
            return Result::invalidArgumentFailure('No media server syncs under the task key "' . $context->getTaskKey() . '".', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $type = $this->typeFor($context->getTaskKey());
        if ($type === null) {
            return Result::invalidArgumentFailure('No media server syncs under the task key "' . $context->getTaskKey() . '".', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $service = MediaServerService::from($type);
        $label = $service->label();

        $chosen = [];
        foreach (ConnectionTypes::find($type)->syncOptions ?? [] as $option) {
            if ((bool) ($context->getConfig()[$option->value] ?? false)) {
                $chosen[] = $option;
            }
        }
        $extras = array_map(static fn(MediaServerSyncOption $option): string => $option->progressPhrase(), $chosen);
        $reporter->emit('running', 5, 'Starting ' . $label . ' metadata sync' . ($extras !== [] ? ' (with ' . implode(' + ', $extras) . ')' : '') . '.', null, 'info');

        $startedAt = DbClock::now();
        try {
            $statsByConnection = $this->mediaServerSync->syncAll($service, new MediaServerSyncRequest(
                checkFiles  : in_array(MediaServerSyncOption::CheckFiles, $chosen, true),
                enrichLeaves: in_array(MediaServerSyncOption::EnrichLeaves, $chosen, true),
            ));
        } catch (Throwable $e) {
            $this->logger->error('Sync threw: ' . $e->getMessage(), LogCategory::forClass(self::class));
            $reporter->emit('failed', 0, FailedRunLine::of('The ' . $label . ' sync', 'it stopped before it finished', 'the sync', Result::runtimeFailure($e->getMessage())), null, 'error');
            return Result::runtimeFailure($e->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $this->episodeMismatch->notify(
            array_map(strval(...), array_keys(array_filter($statsByConnection, static fn(MediaServerSyncStats $stats): bool => $stats->getPagesFailed() === 0))),
            $startedAt,
        );
        if ($statsByConnection === []) {
            return Result::successWithObject(
                new SystemTaskOutcome('No ' . $label . ' connection is enabled, so nothing was read.', false),
                'No enabled ' . $label . ' connections.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $changes = new ChangedRows();
        foreach ($statsByConnection as $stats) {
            $changes->absorb($stats->changedRows());
        }
        $this->announcer->announce($context->getJobId(), $changes);

        // The per-connection key=value breakdown belongs in the log. The task monitor and
        // the event history get the sentence.
        $parts = [];
        $titles = 0;
        $files = 0;
        $unmatched = 0;
        $failedConnections = 0;
        // The servers that did not answer, and those the connection monitor holds unavailable,
        // which the message names together before anything else.
        $notRead = $this->reach->notRead();
        $partlyRead = 0;
        $connections = [];
        foreach ($this->connectionRegistry->getEnabledConnections($type) as $connection) {
            $connections[$connection->id] = $connection;
        }
        /** @var list<string> $paused why each paused connection was not read */
        $paused = [];
        /** @var array<int, list<int>> $tagsReadTitleIds the titles whose tags each connection's sync read; see below */
        $tagsReadTitleIds = [];
        foreach ($statsByConnection as $connectionId => $stats) {
            $titles += $stats->getTitles();
            $files += $stats->getFiles();
            $unmatched += $stats->getUnmatchedFiles();
            $before = $notRead->count();
            if (isset($connections[$connectionId])) {
                $stats->noteNotRead($connections[$connectionId], $notRead);
            }
            if ($stats->pausedBecause() !== '') {
                $paused[] = $stats->pausedBecause();
            } elseif ($stats->getPagesFailed() > 0) {
                $failedConnections++;
                $partlyRead += $notRead->count() === $before ? 1 : 0;
            }
            if ($stats->pausedBecause() === '') {
                $tagsReadTitleIds[$connectionId] = $stats->getTagsReadTitleIds();
            }
            $parts[] = sprintf(
                '%s: titles=%d groups=%d members=%s files=%d unmatched=%d swept=%d people=%d enriched=%d',
                $connectionId,
                $stats->getTitles(),
                $stats->getGroups(),
                CountFormatter::format($stats->getMembers()),
                $stats->getFiles(),
                $stats->getUnmatchedFiles(),
                $stats->getSwept(),
                $stats->getPeopleLinks(),
                $stats->getTitlesEnriched() + $stats->getEntriesEnriched() + $stats->getFilesEnriched(),
            );
        }
        $this->logger->debug($label . ' sync breakdown. ' . implode(' | ', $parts), LogCategory::forClass(self::class));

        // The titles the sync updated are the run's count, which the results bar shows, or the files
        // where it updated files of no title. The files of the titles it updated stay in the line,
        // because they count another thing. A run that read nothing because a server failed counts
        // nothing, because "No changes needed" would hide that it could not look.
        $count = match (true) {
            $titles > 0 => SystemTaskCount::all($titles, 'title', 'titles', 'updated'),
            $files > 0 => SystemTaskCount::all($files, 'file', 'files', 'updated'),
            $partlyRead > 0 || $paused !== [] || $failedConnections > 0 => null,
            default => SystemTaskCount::all(0, 'title', 'titles', 'updated'),
        };
        $message = match (true) {
            $titles > 0 && $files > 0 => sprintf('The sync also brought %s up to date.', CountFormatter::withNoun($files, 'file', 'files')),
            $titles > 0 || $files > 0 => '',
            $partlyRead > 0 => '',
            $paused !== [] || $failedConnections > 0 => $label . ' sync read nothing.',
            default => '',
        };
        if ($partlyRead > 0) {
            $message = trim($message . sprintf(' %s could not be read completely.', CountFormatter::withNoun($partlyRead, 'server', 'servers')));
        }
        if ($unmatched > 0) {
            $message = trim($message . sprintf(' %s lists %s that match no file in the library.', $label, CountFormatter::withNoun($unmatched, 'video', 'videos')));
        }
        if ($paused !== []) {
            $message = trim($message . ' ' . implode(' ', $paused));
            $failedConnections += count($paused);
        }
        // Each connection records the read of the titles whose labels its sync read, as
        // docs/TITLE_TAG_SYNC.md "A read" says. A read of the titles alone keeps a routine sync
        // off the whole-catalog walk, which is docs/LIBRARY_SCAN_CONTRACT.md's rule applied to the
        // sync path. A section whose read failed wrote nothing, and a Plex title whose metadata
        // batch failed keeps the labels an earlier read stored, so neither names a title.
        if ($this->titleTagIntegrationSync !== null) {
            foreach ($tagsReadTitleIds as $connectionId => $titleIds) {
                if ($titleIds === []) {
                    continue;
                }
                $mappingSync = $this->titleTagIntegrationSync->readTags($titleIds, null, [(int) $connectionId], true);
                if ($mappingSync->isFailure()) {
                    $this->logger->warning('Recording the tags of the sync failed: ' . $mappingSync->getMessage(), LogCategory::forClass(self::class));
                }
            }
        }
        // A full sync is the app sync a connection's tag sync runs with. Its labels are
        // current in `labels_json` now, which the tag sync reads for membership. A type with
        // no tag gateway has no tag sync connection, so nothing is queued for it.
        $this->tagSyncTrigger->afterAppSync([$type])
            ->log($this->resultHandler, __METHOD__);
        $message = trim($notRead->sentences('nothing was read from it', 'nothing was read from them') . ' ' . $message);
        // A server read in part, and a paused one, answer, so Settings → Status names neither.
        $onlyUnavailable = $failedConnections > 0 && $partlyRead === 0 && $paused === [] && $this->reach->namesOnlyUnavailable($notRead);
        $outcome = new SystemTaskOutcome($message, $titles > 0 || $files > 0 || $failedConnections > 0, $failedConnections > 0, count: $count, onlyUnavailableConnections: $onlyUnavailable);
        $this->logger->debug($outcome->terminalMessage(), LogCategory::forClass(self::class));

        return Result::successWithObject(
            $outcome,
            $outcome->terminalMessage(),
            $titles > 0 || $files > 0 || $failedConnections > 0 ? LogLevel::Info : LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
