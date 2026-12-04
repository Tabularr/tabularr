<?php

declare(strict_types=1);

namespace App\Library\Merge;

/** What a merge of one title picks for each field, and from which source. */
final readonly class MergeExplanation
{
    /** The source of a field that keeps the value it has, because no source holds one. */
    public const string STORED = 'stored';

    /** The fields {@see missing()} names, in the order a reader looks for them. */
    private const array NAMED = [
        'title', 'summary_id', 'tagline', 'genres_json', 'release_date', 'duration', 'studio', 'certification', 'status', 'countries_json', 'collection',
    ];

    /**
     * @param string $first The source that goes first for the title.
     * @param list<string> $held The sources that hold a row of the title, highest first.
     * @param array<string, array{value: mixed, source: string}> $fields Each canonical title field.
     * @param array<string, mixed> $stored The canonical values as they are now.
     * @param int $names The episodes that have a name.
     * @param int $namesChanged Those whose name differs from the stored one.
     * @param int $namesMissing Those another source than the first one names.
     * @param array<string, int> $namesFrom The changed names by the source they come from.
     * @param bool $originalTitle Whether the title is the one it was released under.
     */
    public function __construct(
        public string $first,
        public array $held,
        public array $fields,
        public array $stored,
        public int $names,
        public int $namesChanged,
        public int $namesMissing,
        public array $namesFrom,
        public bool $originalTitle = false,
    ) {}

    public function text(string $field): string
    {
        $value = $this->fields[$field]['value'] ?? null;

        return is_scalar($value) ? trim((string) $value) : '';
    }

    public function storedText(string $field): string
    {
        $value = $this->stored[$field] ?? null;

        return is_scalar($value) ? trim((string) $value) : '';
    }

    public function source(string $field): string
    {
        return $this->fields[$field]['source'] ?? '';
    }

    public function firstHolds(): bool
    {
        return in_array($this->first, $this->held, true);
    }

    /** The first source after the given one that holds the title, or '' when none does. */
    public function next(): string
    {
        return array_find($this->held, fn(string $source): bool => $source !== $this->first) ?? '';
    }

    /**
     * The fields the first source leaves empty and another source gives, by that source.
     *
     * @return array<string, list<string>> Field names, keyed by source.
     */
    public function missing(): array
    {
        $missing = [];
        foreach (self::NAMED as $field) {
            $source = $this->source($field);
            if ($source !== '' && $source !== self::STORED && $source !== $this->first && !($field === 'title' && $this->originalTitle)) {
                $missing[$source][] = $field;
            }
        }

        return $missing;
    }
}
