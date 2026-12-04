<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Core\Utils\Cast;

/**
 * The rows of the New Subtitles page an action takes: the rows a person checked, by id, or every
 * row a filter matches on every page, which Select All Shown chooses.
 *
 * A selection by filter is read again when the action runs, so it takes the rows that match at
 * that moment, which is what "All 239 subtitles that match the filters are selected, on every
 * page" promises a person.
 */
final readonly class NewSubtitleSelection
{
    /** @param list<int> $ids */
    private function __construct(
        public array $ids,
        public ?NewSubtitleFilter $filter,
    ) {}

    /** @param list<int> $ids The `media_new_subtitles` ids a person checked. */
    public static function ids(array $ids): self
    {
        return new self(array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0))), null);
    }

    /** Every row the filter matches, on every page. */
    public static function matching(NewSubtitleFilter $filter): self
    {
        return new self([], $filter);
    }

    /**
     * Reads `all=1` with the filter's keys, which is Select All Shown, or else `ids[]`.
     *
     * @param array<array-key, mixed> $input
     */
    public static function fromInput(array $input): self
    {
        if (in_array(strtolower(trim(Cast::toString($input['all'] ?? ''))), ['1', 'true', 'on'], true)) {
            return self::matching(NewSubtitleFilter::fromInput($input));
        }

        return self::ids(Cast::toPositiveIntList($input['ids'] ?? [], unique: true));
    }

    public function isEmpty(): bool
    {
        return $this->filter === null && $this->ids === [];
    }
}
