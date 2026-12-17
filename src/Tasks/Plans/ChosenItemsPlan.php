<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * Plan of the Choose Items kind of a staged output's adjustment: the files a task runs on again
 * with the items a person kept, left out, or put in another order, such as the tracks of a file
 * a track removal kept or the parts of a join.
 *
 * ```jsonc
 * { "version": 1,
 *   "entries": [ { "media_file_id": 123, "path": "D:/TV/Show/Show S01E01.mkv",
 *                  "items": [ { "id": "stream:2", "kept": true }, { "id": "stream:3", "kept": false } ] } ] }
 * ```
 *
 * A join's entry may also carry `trims_ms`, the stretches Trim at the Joins cuts out of the joined
 * file, each a start and an end in milliseconds, such as `[[300000, 320000]]`.
 *
 * Each item names an ID the task wrote in its report's adjustment, so the task decides what a
 * kept or a left-out item means for it. See docs/TASK_ENGINE.md "Adjusting a staged output".
 */
final readonly class ChosenItemsPlan implements PlanInterface
{
    /** @param list<ChosenItemsEntry> $entries */
    private function __construct(private array $entries) {}

    #[\Override]
    public static function fromArray(array $raw): Result
    {
        $category = LogCategory::forClass(self::class);
        $version = PlanValidation::requireVersion($raw);
        if ($version->isFailure()) {
            return Result::invalidArgumentFailure($version->getMessage(), LogLevel::Notice)->withCategory($category);
        }
        $rawEntries = PlanValidation::requireEntries($raw);
        if ($rawEntries->isFailure()) {
            return Result::invalidArgumentFailure($rawEntries->getMessage(), LogLevel::Notice)->withCategory($category);
        }

        $entries = [];
        foreach ($rawEntries->getValue() as $rawEntry) {
            $base = PlanValidation::parseBaseEntry($rawEntry);
            if ($base->isFailure()) {
                return Result::invalidArgumentFailure($base->getMessage(), LogLevel::Notice)->withCategory($category);
            }
            $items = self::items($rawEntry['items'] ?? null);
            if ($items === null) {
                return Result::invalidArgumentFailure('A plan entry lists its items, each with an ID and whether it is kept, and each ID once.', LogLevel::Notice)->withCategory($category);
            }
            $trims = self::trims($rawEntry['trims_ms'] ?? []);
            if ($trims === null) {
                return Result::invalidArgumentFailure('A plan entry lists each stretch to cut out as a start and a later end in milliseconds, in order and apart.', LogLevel::Notice)->withCategory($category);
            }
            $entries[] = new ChosenItemsEntry($base->getValue()->mediaFileId, $base->getValue()->path, $items, $trims);
        }

        return Result::successWithObject(new self($entries), 'Plan validated.', LogLevel::Debug)->withCategory($category);
    }

    #[\Override]
    public function targetPaths(): array
    {
        return array_map(static fn(ChosenItemsEntry $entry): string => $entry->path, $this->entries);
    }

    /** @return list<ChosenItemsEntry> */
    #[\Override]
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * The stretches to cut out of an entry, or null when they are not pairs of a start and a later
     * end in milliseconds, in order and apart.
     *
     * @return list<array{int, int}>|null
     */
    private static function trims(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        $trims = [];
        $end = -1;
        foreach ($value as $trim) {
            if (!is_array($trim) || !is_int($trim[0] ?? null) || !is_int($trim[1] ?? null) || $trim[0] < 0 || $trim[1] <= $trim[0] || $trim[0] <= $end) {
                return null;
            }
            $trims[] = [$trim[0], $trim[1]];
            $end = $trim[1];
        }

        return $trims;
    }

    /**
     * The items of an entry, or null when they are not a list of IDs, each named once, with
     * whether it is kept.
     *
     * @return list<array{id: string, kept: bool}>|null
     */
    private static function items(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            return null;
        }
        $items = [];
        $seen = [];
        foreach ($value as $item) {
            $id = is_array($item) ? trim(Cast::toString($item['id'] ?? '')) : '';
            if ($id === '' || isset($seen[$id]) || !is_bool($item['kept'] ?? null)) {
                return null;
            }
            $seen[$id] = true;
            $items[] = ['id' => $id, 'kept' => $item['kept']];
        }

        return $items;
    }
}
