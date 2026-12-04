<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;

/** Queues replacement cleanup without draining workers or contacting a media manager in the request. */
class CleanUpAfterUpgradesLauncher
{
    public function __construct(private readonly TaskHandler $handler, private readonly TaskRegistry $registry) {}

    /**
     * @param list<array{type: string, file: string, title: string, upgrade: string, id: string}> $upgrades
     * @return Result<mixed>
     */
    public function queue(array $upgrades): Result
    {
        $json = Json::encodeStored($upgrades);
        if ($json === null) {
            return Result::invalidJsonFailure('Could not encode the files replaced by the upgrade.');
        }
        return $this->handler->launchDeferred([
            'task_key' => $this->registry->keyFor(CleanUpAfterUpgradesSystemTask::class),
            'target_paths' => array_values(array_unique(array_column($upgrades, 'upgrade'))),
            'options' => ['upgrades_json' => $json],
            'trigger_source' => 'auto',
        ]);
    }
}
