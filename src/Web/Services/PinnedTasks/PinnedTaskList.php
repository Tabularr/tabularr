<?php

declare(strict_types=1);

namespace App\Web\Services\PinnedTasks;

/**
 * The pinned task keys in the order they are shown, and the ordering that produced it.
 *
 * `toArray()` is the shape the browser receives in `window.mediaUiBootstrap.pinnedTasks` and
 * in every response from `/ui/task-pins/*`.
 */
final readonly class PinnedTaskList
{
    /**
     * @param list<string> $taskKeys
     */
    public function __construct(
        public PinnedTaskOrder $order,
        public array $taskKeys,
    ) {}

    /**
     * @return array{order: string, task_keys: list<string>}
     */
    public function toArray(): array
    {
        return [
            'order'    => $this->order->value,
            'task_keys' => $this->taskKeys,
        ];
    }
}
