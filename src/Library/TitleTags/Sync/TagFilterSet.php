<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Models\Result;
use App\Core\Utils\Json;

/** An ordered set that reports the first filter matching a remote tag. */
final readonly class TagFilterSet
{
    /** @param list<TagFilter> $filters */
    private function __construct(private array $filters) {}

    /**
     * Parses the rows saved for a connection or a group's join filters.
     *
     * @param array<int|string, mixed> $rows
     * @return Result<self>
     */
    public static function fromArray(array $rows): Result
    {
        if (!array_is_list($rows)) {
            return Result::invalidArgumentFailure('Filters must be a list.');
        }
        $filters = [];
        foreach ($rows as $index => $row) {
            $parsed = TagFilter::fromArray($row, 'Filter ' . ($index + 1));
            if ($parsed->isFailure()) {
                return $parsed;
            }
            $filters[] = $parsed->getValue();
        }

        return Result::successWithObject(new self($filters));
    }

    /** A set with no filters, which matches no tag. */
    public static function empty(): self
    {
        return new self([]);
    }

    /** @return Result<self> */
    public static function fromJson(string $json): Result
    {
        $rows = Json::decodeValue($json, $jsonError);
        if ($jsonError !== null || !str_starts_with(ltrim($json), '[') || !is_array($rows)) {
            return Result::invalidArgumentFailure('Filters must be a JSON list.');
        }

        return self::fromArray($rows);
    }

    /** @return list<TagFilter> */
    public function filters(): array
    {
        return $this->filters;
    }

    /** @return list<array{field: string, operator: string, value: string|int}> */
    public function toArray(): array
    {
        return array_map(static fn(TagFilter $filter): array => $filter->toArray(), $this->filters);
    }

    /**
     * Returns the first matching filter or null when none matches.
     *
     * @return Result<TagFilter|null>
     */
    public function firstMatch(string $name, int $titles): Result
    {
        foreach ($this->filters as $filter) {
            $matched = $filter->matches($name, $titles);
            if ($matched->isFailure()) {
                return $matched;
            }
            if ($matched->getValue()) {
                return Result::successWithNullableObject($filter, TagFilter::class);
            }
        }

        return Result::successWithNullableObject(null, TagFilter::class);
    }
}
