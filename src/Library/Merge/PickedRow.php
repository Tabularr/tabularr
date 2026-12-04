<?php

declare(strict_types=1);

namespace App\Library\Merge;

use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/** What a merge picks for one title, season, or episode, and from which source. */
final readonly class PickedRow
{
    /**
     * @param array<string, array{value: mixed, source: string}> $fields The fields a source gives, by canonical name.
     * @param list<string> $answering The sources that hold a row of it, whatever the row gives.
     * @param array<string, list<array{value: mixed, source: string}>> $holders By field, every source in the field's
     *        order that holds a value of it, first in rank first, so the first is the one in `$fields`.
     * @param int|null $season The season number of a season or an episode, or null for a title.
     * @param int|null $number The episode's own number, or null for a title or a season.
     */
    public function __construct(
        public array $fields,
        public array $answering,
        public array $holders = [],
        public ?int $season = null,
        public ?int $number = null,
    ) {}

    /**
     * The sources that hold the field, with their values, first in rank first.
     *
     * @return list<array{value: mixed, source: string}>
     */
    public function holdersOf(string $field): array
    {
        return $this->holders[$field] ?? [];
    }

    /** The field's text, or '' where nothing gives one. */
    public function text(string $field): string
    {
        $value = $this->fields[$field]['value'] ?? null;

        return is_scalar($value) ? trim((string) $value) : '';
    }

    public function integer(string $field): ?int
    {
        return RowCast::nullableInt($this->fields[$field]['value'] ?? null);
    }

    public function number(string $field): ?float
    {
        $value = $this->fields[$field]['value'] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    /** @return list<string> the texts of a field that is stored as a JSON list */
    public function texts(string $field): array
    {
        $value = $this->fields[$field]['value'] ?? null;
        $decoded = is_string($value) ? Json::decodeValue($value, $problem) : null;

        return is_array($decoded) ? array_values(array_filter(array_map(static fn(mixed $text): string => is_string($text) ? trim($text) : '', $decoded), static fn(string $text): bool => $text !== '')) : [];
    }

    /** The source of the field, or '' where nothing gives it. */
    public function source(string $field): string
    {
        return $this->fields[$field]['source'] ?? '';
    }
}
