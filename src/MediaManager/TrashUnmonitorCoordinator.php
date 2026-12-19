<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Models\MonitorTarget;
use App\MediaManager\Models\TrashUnmonitorPlan;
use App\MediaManager\Repositories\TrashUnmonitorRepository;

/**
 * Routes a trash's unmonitor to the media manager that covers the title, and a restore's
 * monitor-again to the connection that recorded it.
 *
 * {@see \App\Tasks\User\Manage\MoveToTrash} plans one title's files before any of them moves,
 * applies the plan, and only then trashes them. A restore hands the file back through
 * {@see afterRestore()}, which forgets the file's records and monitors again only what the
 * trash switched off, through each recording connection's {@see MediaManagerTrashUnmonitor}.
 */
class TrashUnmonitorCoordinator
{
    public function __construct(
        private readonly MediaManagerPathContexts    $pathContexts,
        private readonly MediaManagerTrashUnmonitors $unmonitors,
        private readonly TrashUnmonitorRepository    $unmonitored,
        private readonly ConnectionRepository        $connections,
        private readonly ConnectionRegistry          $registry,
        private readonly ResultHandler               $resultHandler,
        private readonly LoggerInterface             $logger,
    ) {}

    /**
     * Decides what trashing these files of one title unmonitors. A title no media manager
     * covers, or one whose media manager monitors nothing, needs nothing.
     *
     * @param array<int, array{mediaFileId: int|null, path: string}> $files Every file of the title in this trash, by the caller's key.
     */
    public function plan(string $titlePath, array $files): TrashUnmonitorPlan
    {
        $mediaFileIds = array_map(static fn(array $file): ?int => $file['mediaFileId'], $files);

        $context = $this->pathContexts->contextFor($titlePath);
        if ($context === null) {
            return TrashUnmonitorPlan::nothing($titlePath, $mediaFileIds, 'No media manager covers "' . $titlePath . '", so nothing was unmonitored.');
        }
        $unmonitor = $this->unmonitors->forType($context->type);
        if ($unmonitor === null) {
            return TrashUnmonitorPlan::nothing($titlePath, $mediaFileIds, ConnectionTypeCatalog::label($context->type) . ' has nothing to unmonitor.');
        }

        return $unmonitor->plan($titlePath, $files);
    }

    /**
     * Switches off what the plan names through the media manager that covers its title. A
     * failure means nothing was unmonitored and the plan's files must stay put.
     *
     * @return Result<null>
     */
    public function apply(TrashUnmonitorPlan $plan): Result
    {
        if ($plan->target === null || $plan->unmonitor === []) {
            return Result::noOp('Nothing to unmonitor.');
        }
        $context = $this->pathContexts->contextFor($plan->titlePath);
        $unmonitor = $context === null ? null : $this->unmonitors->forType($context->type);
        if ($unmonitor === null) {
            return Result::runtimeFailure('The media manager connection for "' . LogText::path($plan->titlePath) . '" went away before the unmonitor. The file stays in place.');
        }

        return $unmonitor->apply($plan);
    }

    /**
     * Forgets what trashing this file unmonitored, and monitors it again through each
     * connection whose Scan Requests choice accepts this app's changes.
     *
     * The rows go either way, because the file is back. An item another trashed file still
     * names stays unmonitored. Monitoring is best effort, since the file is already restored
     * and the media manager only stops looking for an upgrade while it stays unmonitored.
     *
     * `$restoredPath` is where the file is again, which each connection holds its recorded items
     * against before it monitors them. Null is for a file that stayed in place in the run that
     * unmonitored it, whose items that run read a moment ago.
     *
     * @return Result<string> What was monitored again, for the restore's log.
     */
    public function afterRestore(int $mediaFileId, ?string $restoredPath): Result
    {
        $released = $this->unmonitored->release($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($released->isFailure()) {
            return $released;
        }
        $items = $released->getValue();
        if ($items === []) {
            return Result::noOp('The trash unmonitored nothing for this file.');
        }

        /** @var array<string, array{connectionId: int, target: MonitorTarget, ids: list<int>}> $groups */
        $groups = [];
        foreach ($items as $item) {
            $key = $item['connection_id'] . ':' . $item['target']->value;
            $groups[$key]['connectionId'] = $item['connection_id'];
            $groups[$key]['target'] = $item['target'];
            $groups[$key]['ids'][] = $item['remote_id'];
        }

        $notes = [];
        foreach ($groups as $group) {
            $connection = $this->usableConnection($group['connectionId']);
            $unmonitor = $connection === null ? null : $this->unmonitors->forType($connection->type);
            $note = $connection === null || $unmonitor === null
                ? null
                : $unmonitor->monitorAgain($connection, $group['connectionId'], $group['target'], $group['ids'], $restoredPath);
            if ($note === null) {
                $note = ($connection->name ?? 'The connection the trash unmonitored in')
                    . NameMark::fromStars(' is gone, disabled, or has *Scan Requests* set to *Off*, so ')
                    . $group['target']->value . ' ' . implode(', ', $group['ids']) . ' stays unmonitored.';
                $this->logger->info($note, LogCategory::forClass(self::class));
            }
            $notes[] = $note;
        }

        return Result::successWithString(implode(' ', $notes));
    }

    /** A usable connection by its `connections` id, or null. */
    private function usableConnection(int $connectionId): ?Connection
    {
        $resolved = $this->connections->resolveById($connectionId)->log($this->resultHandler, __METHOD__);
        if ($resolved->isFailure()) {
            return null;
        }
        $identity = $resolved->getValue();
        $connection = $identity === null ? null : $this->registry->getConnection($identity['config_key']);

        return $connection !== null && $connection->isUsable() ? $connection : null;
    }
}
