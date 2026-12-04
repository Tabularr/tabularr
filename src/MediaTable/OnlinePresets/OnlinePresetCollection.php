<?php

declare(strict_types=1);

namespace App\MediaTable\OnlinePresets;

use App\Core\Utils\VisibleText;

/**
 * A collection of the preset website: a named set of presets by an author or the project, with the file of
 * each, as the website's answer for one collection gives it. Strangers wrote its texts, which are cut and
 * cleaned as an entry's are.
 */
final readonly class OnlinePresetCollection
{
    /** The most presets one collection brings, above what the website takes. */
    public const int MOST_PRESETS = 100;

    private const array LENGTHS = ['name' => 100, 'author' => 60, 'description' => 400];

    private const int MOST_VERSIONS = 99_999;

    /** @param list<OnlinePreset> $presets */
    private function __construct(
        public string $id,
        public string $name,
        public string $author,
        public string $description,
        public int $number,
        public string $updated,
        public array $presets,
    ) {}

    /**
     * The collection of an answer, or null for one that is not the collection asked for.
     *
     * The website gives a collection no version, so its number is 0 unless the answer names one.
     *
     * @param array<array-key, mixed> $collection The answer's `collection`.
     * @param array<array-key, mixed> $presets The answer's `presets`, each an entry of the list with its `file`.
     */
    public static function fromAnswer(string $id, array $collection, array $presets): ?self
    {
        $name = self::text($collection, 'name');
        if (($collection['id'] ?? null) !== $id || $name === '' || !array_is_list($presets)) {
            return null;
        }
        $kept = [];
        foreach (array_slice($presets, 0, self::MOST_PRESETS) as $member) {
            $entry = OnlinePresetEntry::fromList($member);
            if ($entry !== null && $entry->file !== '') {
                $kept[] = new OnlinePreset($entry, $entry->file);
            }
        }
        $number = $collection['number'] ?? null;
        $updated = $collection['updated'] ?? null;

        return new self(
            $id,
            $name,
            self::text($collection, 'author'),
            self::text($collection, 'description'),
            is_int($number) && $number >= 1 && $number <= self::MOST_VERSIONS ? $number : 0,
            is_string($updated) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $updated) === 1 ? $updated : '',
            $kept,
        );
    }

    /**
     * What a review shows of the collection itself.
     *
     * @return array{id: string, name: string, author: string, description: string, number: int, updated: string}
     */
    public function head(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'author' => $this->author, 'description' => $this->description, 'number' => $this->number, 'updated' => $this->updated];
    }

    /** @param array<array-key, mixed> $data */
    private static function text(array $data, string $key): string
    {
        $text = $data[$key] ?? null;

        return is_string($text) ? VisibleText::withoutStackedMarks(VisibleText::clean(mb_substr(mb_scrub($text, 'UTF-8'), 0, self::LENGTHS[$key], 'UTF-8'))) : '';
    }
}
