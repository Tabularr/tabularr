<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * One file a task runs on again with the items a person chose in Choose Items on its staged
 * output: each item by the ID the task gave it in its report, in the order the person left them,
 * and whether it is kept. The task reads the IDs it wrote itself, such as `stream:3` for a track,
 * and an ID it does not know changes nothing.
 *
 * `trimsMs` holds the stretches a person marked in Trim at the Joins, each a start and an end in
 * milliseconds of the items joined whole, in order and apart, which Join Video Parts cuts out of
 * the joined file. It is empty for every other run.
 */
final readonly class ChosenItemsEntry implements PlanEntryInterface
{
    /**
     * @param list<array{id: string, kept: bool}> $items
     * @param list<array{int, int}> $trimsMs
     */
    public function __construct(
        public int    $mediaFileId,
        public string $path,
        public array  $items,
        public array  $trimsMs = [],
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
