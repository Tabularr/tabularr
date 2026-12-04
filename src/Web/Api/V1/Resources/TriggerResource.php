<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerHookPath;
use App\Tasks\Triggers\TriggerTaskRefusal;
use App\Web\Api\V1\Http\Timestamp;

/**
 * A trigger, which starts its task when its app calls the trigger's hook, as v1 answers it.
 * `components.schemas.Trigger` in `api/openapi.yaml` describes the same shape.
 *
 * The token the trigger accepts is not named, because tokens are not a v1 resource.
 * `hasToken` says whether one is chosen, since a trigger without one cannot fire. A trigger
 * whose task a trigger can no longer start is `enabled: false`, as the Triggers page shows
 * it, though its stored switch stays on until its first call turns it off, because it never
 * starts its task.
 */
final class TriggerResource
{
    public function __construct(
        private readonly TaskRegistry $taskRegistry,
    ) {}

    /**
     * @param array<int, string> $presetUids Every task preset's uid, keyed by its row id.
     * @return array<string, mixed>
     */
    public function toArray(Trigger $trigger, array $presetUids): array
    {
        $uids = [];
        foreach ($trigger->presetIds as $presetId) {
            if (isset($presetUids[$presetId])) {
                $uids[] = $presetUids[$presetId];
            }
        }

        return [
            'uid'        => $trigger->uid,
            'name'       => $trigger->name,
            'source'     => $trigger->source,
            'taskKey'    => $trigger->taskKey,
            'presetUids' => $uids,
            'enabled'    => $trigger->isEnabled && TriggerTaskRefusal::forTask($this->taskRegistry, $trigger->taskKey) === '',
            'hasToken'   => $trigger->tokenId !== null,
            'hookMethod' => $trigger->httpMethod(),
            'hookPath'   => TriggerHookPath::of($trigger->uid),
            'createdAt'  => Timestamp::fromDb($trigger->createdAt),
            'updatedAt'  => Timestamp::fromDb($trigger->updatedAt),
        ];
    }
}
