<?php

declare(strict_types=1);

namespace Site\Changelog;

/**
 * One version of the changelog with its shown entries, its summary and its highlights.
 *
 * @phpstan-import-type EntryArray from ChangelogEntry
 * @phpstan-type VersionArray array{slug: string, label: string, date: ?string, summary: string, highlights: list<int>, entries: list<EntryArray>}
 */
final readonly class ChangelogVersion
{
    /**
     * The kind of entry a reader acts on before updating. Its entries show on the highlights page
     * whether or not the highlights file names them, and the full list opens them.
     */
    public const string BEFORE_YOU_UPDATE = 'Before You Update';

    /**
     * @param string $slug The URL segment: `next` for the Unreleased block, else the version.
     * @param ?string $date The release date as `Y-m-d`, or null while the version is in progress.
     * @param list<int> $highlights Indexes into `$entries`, in the order the highlights file lists them.
     * @param list<ChangelogEntry> $entries
     */
    public function __construct(
        public string $slug,
        public string $label,
        public ?string $date,
        public string $summary,
        public array $highlights,
        public array $entries,
    ) {}

    /**
     * @param VersionArray $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            $data['slug'],
            $data['label'],
            $data['date'],
            $data['summary'],
            $data['highlights'],
            array_map(ChangelogEntry::fromArray(...), $data['entries']),
        );
    }

    public function url(): string
    {
        return '/changelog/' . $this->slug;
    }

    /**
     * The date in full, such as "July 26, 2026", or the empty string while in progress.
     */
    public function longDate(): string
    {
        return $this->formatDate('F j, Y');
    }

    /**
     * The date as the version list shows it, such as "Jul 26, 2026".
     */
    public function shortDate(): string
    {
        return $this->formatDate('M j, Y');
    }

    /**
     * The highlighted entries and every Before You Update entry, grouped by kind, kinds in the
     * order the changelog writes them, which puts Before You Update first.
     *
     * @return array<string, list<ChangelogEntry>>
     */
    public function highlightsByKind(): array
    {
        $indexes = $this->highlights;
        foreach ($this->entries as $index => $entry) {
            if ($entry->kind === self::BEFORE_YOU_UPDATE && !in_array($index, $indexes, true)) {
                $indexes[] = $index;
            }
        }
        $entries = array_map(fn(int $index): ChangelogEntry => $this->entries[$index], $indexes);

        return self::byKind($this->kindOrder(), $entries);
    }

    /**
     * Every entry grouped by kind, then by category, categories in alphabetical order.
     * Entries with no category sit under the empty string key, after the categories.
     *
     * @return array<string, array<string, list<ChangelogEntry>>>
     */
    public function entriesByKindAndCategory(): array
    {
        $grouped = [];
        foreach (self::byKind($this->kindOrder(), $this->entries) as $kind => $entries) {
            $categories = [];
            foreach ($entries as $entry) {
                $categories[$entry->category ?? ''][] = $entry;
            }
            uksort($categories, static fn(string $a, string $b): int => ($a === '') <=> ($b === '') ?: strcmp($a, $b));
            $grouped[$kind] = $categories;
        }

        return $grouped;
    }

    /**
     * @return list<string>
     */
    private function kindOrder(): array
    {
        return array_values(array_unique(array_map(static fn(ChangelogEntry $entry): string => $entry->kind, $this->entries)));
    }

    /**
     * @param list<string> $order
     * @param list<ChangelogEntry> $entries
     * @return array<string, list<ChangelogEntry>>
     */
    private static function byKind(array $order, array $entries): array
    {
        $grouped = array_fill_keys($order, []);
        foreach ($entries as $entry) {
            $grouped[$entry->kind][] = $entry;
        }

        return array_filter($grouped, static fn(array $group): bool => $group !== []);
    }

    private function formatDate(string $format): string
    {
        $date = $this->date === null ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $this->date);

        return $date === false ? '' : $date->format($format);
    }
}
