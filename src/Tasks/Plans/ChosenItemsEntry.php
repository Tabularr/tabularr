<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * One file a task runs on again with the items a person chose in Choose Items on its staged
 * output: each item by the ID the task gave it in its report, in the order the person left them,
 * and whether it is kept. The task reads the IDs it wrote itself, such as `stream:3` for a track,
 * and an ID it does not know changes nothing.
 */
final readonly class ChosenItemsEntry implements PlanEntryInterface
{
    /** @param list<array{id: string, kept: bool}> $items */
    public function __construct(
        public int    $mediaFileId,
        public string $path,
        public array  $items,
    ) {}

    #[\Override]
    public function targetPath(): string
    {
        return $this->path;
    }

    /** Whether the person chose to keep the item `$id`. */
    public function keeps(string $id): bool
    {
        foreach ($this->items as $item) {
            if ($item['id'] === $id) {
                return $item['kept'];
            }
        }

        return false;
    }

    /**
     * The IDs of the items kept, in the person's order.
     *
     * @return list<string>
     */
    public function keptInOrder(): array
    {
        return array_values(array_map(
            static fn(array $item): string => $item['id'],
            array_filter($this->items, static fn(array $item): bool => $item['kept']),
        ));
    }
}
