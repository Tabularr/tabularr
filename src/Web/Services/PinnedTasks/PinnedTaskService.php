<?php

declare(strict_types=1);

namespace App\Web\Services\PinnedTasks;

use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;

/**
 * The tasks pinned in the Run Task modal, stored in `app_settings` as one JSON document.
 *
 * It is the one authority on the order the pins are shown in. The task panel header, the
 * context menu and the modal's Pinned view all list `current()->taskKeys` as given. A pin
 * names a task key that the registry still declares and the modal can launch, and any other
 * id is dropped when the list is read.
 *
 * Every change is applied to the stored list rather than replacing it with the caller's
 * copy, so a tab that loaded before another tab pinned a task keeps that pin when it saves.
 */
final class PinnedTaskService
{
    public const string SETTING_KEY = 'task_picker.pinned_tasks';

    public function __construct(
        private readonly AppSettingsRepository $settingsRepository,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** The pinned tasks in the order they are shown. */
    public function current(): PinnedTaskList
    {
        [$order, $taskKeys] = $this->stored();

        return $this->present($order, $taskKeys);
    }

    /**
     * Pins a task. Under a custom order it goes to the bottom, below the order the user made.
     *
     * @return Result<PinnedTaskList>
     */
    public function pin(string $taskKey): Result
    {
        if (!$this->isPinnable($taskKey)) {
            return Result::invalidArgumentFailure('Task "' . $taskKey . '" cannot be pinned.', LogLevel::Notice);
        }

        [$order, $taskKeys] = $this->stored();
        if (!in_array($taskKey, $taskKeys, true)) {
            $taskKeys[] = $taskKey;
        }

        return $this->save($order, $taskKeys);
    }

    /** @return Result<PinnedTaskList> */
    public function unpin(string $taskKey): Result
    {
        [$order, $taskKeys] = $this->stored();

        return $this->save($order, array_values(array_filter(
            $taskKeys,
            static fn(string $id): bool => $id !== $taskKey,
        )));
    }

    /**
     * Stores the dragged order and switches to a custom order.
     *
     * An id that is not pinned is ignored. A pinned id the caller did not send keeps its
     * pin and goes to the bottom, because the caller's list is older than the store.
     *
     * @param list<string> $orderedTaskKeys
     * @return Result<PinnedTaskList>
     */
    public function reorder(array $orderedTaskKeys): Result
    {
        [, $taskKeys] = $this->stored();

        $reordered = [];
        foreach ($orderedTaskKeys as $id) {
            if (in_array($id, $taskKeys, true) && !in_array($id, $reordered, true)) {
                $reordered[] = $id;
            }
        }
        foreach ($taskKeys as $id) {
            if (!in_array($id, $reordered, true)) {
                $reordered[] = $id;
            }
        }

        return $this->save(PinnedTaskOrder::Custom, $reordered);
    }

    /**
     * Drops the custom order and sorts the pins by label again.
     *
     * @return Result<PinnedTaskList>
     */
    public function sortAlphabetically(): Result
    {
        [, $taskKeys] = $this->stored();

        return $this->save(PinnedTaskOrder::Alphabetical, $taskKeys);
    }

    /**
     * @param list<string> $taskKeys
     * @return Result<PinnedTaskList>
     */
    private function save(PinnedTaskOrder $order, array $taskKeys): Result
    {
        $list = $this->present($order, $taskKeys);

        $written = $this->settingsRepository->upsertJson(self::SETTING_KEY, $list->toArray());
        if ($written->isFailure()) {
            return Result::databaseFailure('The pinned tasks could not be saved: ' . ReaderMessage::of($written))->withFailureReason(MessageAudience::Reader)->withCause($written);
        }

        return Result::successWithObject($list, 'Saved ' . CountFormatter::withNoun(count($list->taskKeys), 'pinned task', 'pinned tasks') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The stored order and ids, or the registry default when nothing is stored or the read fails.
     *
     * @return array{PinnedTaskOrder, list<string>}
     */
    private function stored(): array
    {
        $read = $this->settingsRepository->getByKey(self::SETTING_KEY)->log($this->resultHandler, __METHOD__);
        $value = $read->isSuccess() ? ($read->getValue()['value'] ?? null) : null;
        if (!is_array($value)) {
            $value = Json::decodeObjectOrEmpty(SettingsRegistry::defaultFor(self::SETTING_KEY));
        }

        $order = PinnedTaskOrder::tryFrom(Cast::toString($value['order'] ?? '')) ?? PinnedTaskOrder::Alphabetical;

        $taskKeys = [];
        $rawIds = $value['task_keys'] ?? [];
        foreach (is_array($rawIds) ? $rawIds : [] as $rawId) {
            $id = trim(Cast::toString($rawId));
            if ($id !== '' && !in_array($id, $taskKeys, true)) {
                $taskKeys[] = $id;
            }
        }

        return [$order, $taskKeys];
    }

    /**
     * Drops the ids the modal cannot launch and applies the order.
     *
     * @param list<string> $taskKeys
     */
    private function present(PinnedTaskOrder $order, array $taskKeys): PinnedTaskList
    {
        $definitions = $this->taskRegistry->all();
        $pinned = [];
        foreach ($taskKeys as $id) {
            $definition = $definitions[$id] ?? null;
            if ($definition !== null && $definition->isTaskPickerEligible()) {
                $pinned[] = $definition;
            }
        }

        if ($order === PinnedTaskOrder::Alphabetical) {
            usort($pinned, static fn(TaskDefinition $a, TaskDefinition $b): int => strnatcasecmp($a->getLabel(), $b->getLabel())
                ?: strcmp($a->getKey(), $b->getKey()));
        }

        return new PinnedTaskList(
            $order,
            array_map(static fn(TaskDefinition $definition): string => $definition->getKey(), $pinned),
        );
    }

    private function isPinnable(string $taskKey): bool
    {
        $definition = $this->taskRegistry->get($taskKey);

        return $definition !== null && $definition->isTaskPickerEligible();
    }
}
