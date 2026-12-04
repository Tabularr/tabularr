<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\TaskPreset;

/**
 * What a delayed Edit Tracks launch keeps on its job so the run plans its files when it starts,
 * under the job option {@see OPTION}: the presets as they were at the call, the files it named by
 * id, and whether it reads its named folders from the disk.
 *
 * A delayed trigger, such as Bazarr's, waits for the files to settle before the run starts, so a
 * plan made at the call would leave out a video that lands in a named folder during the wait, and
 * would plan a file that changes during the wait from its tracks before the change. The presets
 * are kept as they were at the call, as a job keeps them for every other launch, so an edit of a
 * preset during the wait changes nothing the run does. It is engine plumbing that the launch
 * writes past the sanitizer, like `scan_gates`, and no request can set it.
 */
final readonly class TrackEditPlanAtStart
{
    /** The job option the launch keeps this under. */
    public const string OPTION = 'track_edit_plan_at_start';

    /**
     * @param list<TaskPreset> $presets
     * @param list<int> $mediaFileIds
     */
    public function __construct(
        public array $presets,
        public array $mediaFileIds,
        public bool $walksFolders,
    ) {}

    /** @return array{presets: list<array{id: int, name: string, task_key: string, options: array<array-key, mixed>}>, media_file_ids: list<int>, walks_folders: bool} */
    public function toOption(): array
    {
        return [
            'presets' => array_map(static fn(TaskPreset $preset): array => [
                'id' => $preset->id,
                'name' => $preset->presetName,
                'task_key' => $preset->taskKey,
                'options' => $preset->options,
            ], $this->presets),
            'media_file_ids' => $this->mediaFileIds,
            'walks_folders' => $this->walksFolders,
        ];
    }

    /**
     * What the run's options keep under {@see OPTION}, or null when they keep nothing usable.
     *
     * @param array<string, mixed> $options
     */
    public static function fromOptions(array $options): ?self
    {
        $raw = $options[self::OPTION] ?? null;
        if (!is_array($raw) || !is_array($raw['presets'] ?? null) || $raw['presets'] === []) {
            return null;
        }
        $presets = [];
        foreach ($raw['presets'] as $preset) {
            if (!is_array($preset) || !is_array($preset['options'] ?? null)) {
                return null;
            }
            $presets[] = new TaskPreset(
                Cast::toInt($preset['id'] ?? 0),
                Cast::toString($preset['name'] ?? ''),
                Cast::toString($preset['task_key'] ?? ''),
                null,
                Cast::toStringKeyedArray($preset['options']),
                '',
                '',
                null,
                null,
            );
        }
        $ids = is_array($raw['media_file_ids'] ?? null) ? $raw['media_file_ids'] : [];

        return new self(
            $presets,
            Cast::toUniquePositiveIntList(array_map(static fn(mixed $id): int => Cast::toInt($id), $ids)),
            Cast::toBool($raw['walks_folders'] ?? false),
        );
    }
}
