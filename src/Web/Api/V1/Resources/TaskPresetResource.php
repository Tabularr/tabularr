<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Core\Utils\NameMark;
use App\Tasks\Execution\Models\TaskPreset;
use App\Web\Api\V1\Http\Timestamp;

/**
 * A task preset, a named set of a task's options, as v1 answers it.
 * `components.schemas.TaskPreset` in `api/openapi.yaml` describes the same shape.
 *
 * Its option keys stay snake_case, because they name the task's declared options, as
 * {@see TaskResource} lists them.
 */
final class TaskPresetResource
{
    /**
     * @param array<string, mixed> $options The preset's options as the caller reads them, its libraries and connections by key.
     * @return array<string, mixed>
     */
    public static function toArray(TaskPreset $preset, array $options): array
    {
        return [
            'uid'         => $preset->uid,
            'name'        => $preset->presetName,
            'taskKey'     => $preset->taskKey,
            'description' => $preset->description === null || trim($preset->description) === '' ? null : NameMark::plain($preset->description),
            'options'     => $options === [] ? new \stdClass() : $options,
            'builtIn'     => $preset->isBuiltIn(),
            'createdAt'   => Timestamp::fromDb($preset->createdAt),
            'updatedAt'   => Timestamp::fromDb($preset->updatedAt),
        ];
    }
}
