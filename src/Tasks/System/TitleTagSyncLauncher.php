<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Library\TitleTags\Sync\TagSyncSchedule;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Library\TitleTags\Sync\TagSyncTrigger;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use Override;

/**
 * Queues Sync Title Tags for the connections whose tag sync runs with their app.
 *
 * One launch covers every such connection the app's sync reached, so a Scan & Update over
 * three Servarr connections queues one reconcile rather than three. The reconcile task runs
 * one at a time, so a launch while another runs waits in the queue.
 */
final class TitleTagSyncLauncher implements TagSyncTrigger
{
    public function __construct(
        private readonly TagSyncSettingsService $settingsService,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
    ) {}

    /**
     * @param list<string> $types
     * @param list<int>|null $connectionIds
     * @return Result<list<int>>
     */
    #[Override]
    public function afterAppSync(array $types, ?array $connectionIds = null): Result
    {
        $connections = $this->settingsService->connections();
        if ($connections->isFailure()) {
            return $connections;
        }

        $due = [];
        foreach ($connections->getValue() as $connection) {
            if (self::syncsWithApp($connection, $types, $connectionIds)) {
                $due[] = $connection->connectionId;
            }
        }
        if ($due === []) {
            return Result::successWithArray([], 'No tag sync runs with Tabularr.', LogLevel::Debug);
        }

        $launched = $this->taskHandler->launch([
            'task_key' => $this->taskRegistry->keyFor(SyncTitleTagsSystemTask::class),
            'trigger_source' => 'auto',
            'options' => ['connection_ids' => $due],
        ]);
        if ($launched->isFailure()) {
            return $launched;
        }

        return Result::successWithArray(
            $due,
            sprintf('Queued the tag sync of %s after their app synced.', CountFormatter::withNoun(count($due), 'connection', 'connections')),
            LogLevel::Debug,
        );
    }

    /**
     * @param list<string> $types
     * @param list<int>|null $connectionIds
     */
    private static function syncsWithApp(TagSyncConnection $connection, array $types, ?array $connectionIds): bool
    {
        return $connection->settings->mode !== TagSyncMode::Off
            && $connection->settings->schedule === TagSyncSchedule::WithApp
            && in_array($connection->type, $types, true)
            && ($connectionIds === null || in_array($connection->connectionId, $connectionIds, true));
    }
}
