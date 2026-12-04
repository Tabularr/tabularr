<?php

declare(strict_types=1);

namespace App\MediaTable\OnlinePresets;

use App\Config\SettingsRegistry;
use App\Core\Utils\VisibleText;
use App\MediaTable\Presets\PresetFileReader;

/**
 * One preset as the preset website's list names it, with its standing, the date and the author's note of its
 * version and, from the list's second version on, its file, so that a newer version is seen and reviewed without a request.
 *
 * Strangers wrote every text of it, so each is cut to a length and loses the characters that do not
 * show or that reverse the order, and the marks that draw over the lines around it. A field that is not
 * what the website sends reads as none, and the preset stays.
 */
final readonly class OnlinePresetEntry
{
    /** The most characters of each text, which is what the website takes or more. */
    private const array LENGTHS = ['name' => 100, 'category' => 100, 'description' => 400, 'words' => 200, 'author' => 60, 'license' => 40, 'note' => 300];

    /** The most a count of ratings or saves can be. */
    private const int MOST_COUNT = 1_000_000_000;

    /** The key of a kept entry the website no longer had when it was asked for. Its list holds none. */
    public const string GONE = 'is_gone';

    /** The kind of a tag set, which the Title Tags page imports rather than a builder. */
    public const string TAG_SET = 'tag_set';

    /** The kinds an entry can be. */
    public const array KINDS = [...PresetFileReader::KINDS, self::TAG_SET];

    /** The most versions one preset can have. */
    private const int MOST_VERSIONS = 99_999;

    private function __construct(
        public string $id,
        public string $kind,
        public string $name,
        public string $category,
        public string $description,
        public string $words,
        public string $author,
        public string $license,
        public int $number,
        public bool $isGone = false,
        public string $published = '',
        public string $updated = '',
        public string $note = '',
        public int $ratings = 0,
        public ?float $average = null,
        public ?float $order = null,
        public int $saves = 0,
        public string $file = '',
    ) {}

    /** The entry of a list, or null for one this version cannot use. */
    public static function fromList(mixed $data): ?self
    {
        if (!is_array($data)) {
            return null;
        }
        $id = $data['id'] ?? null;
        $kind = $data['kind'] ?? null;
        $number = $data['number'] ?? null;
        $name = self::text($data, 'name');
        $rating = is_array($data['rating'] ?? null) ? $data['rating'] : [];
        $file = $data['file'] ?? null;
        if (!is_string($id) || !self::isId($id) || !is_string($kind) || !in_array($kind, self::KINDS, true) || $name === '') {
            return null;
        }

        return new self(
            $id,
            $kind,
            $name,
            self::text($data, 'category'),
            self::text($data, 'description'),
            self::text($data, 'words'),
            self::text($data, 'author'),
            self::text($data, 'license'),
            is_int($number) && $number >= 1 && $number <= self::MOST_VERSIONS ? $number : 1,
            ($data[self::GONE] ?? false) === true,
            self::day($data['published'] ?? null),
            self::day($data['updated'] ?? null),
            self::text($data, 'note'),
            self::count($rating['count'] ?? null),
            self::score($rating['average'] ?? null),
            self::score($rating['order'] ?? null),
            self::count($data['saves'] ?? null),
            is_string($file) && strlen($file) <= SettingsRegistry::ONLINE_PRESETS_PRESET_MAX_BYTES ? $file : '',
        );
    }

    /** Whether a text is a preset's id, which is all of it an address of the website holds. */
    public static function isId(string $id): bool
    {
        return preg_match('/^[0-9a-f]{8}$/D', $id) === 1;
    }

    /**
     * The entry as the list gives it, which reads back as the same entry.
     *
     * @return array{id: string, kind: string, name: string, category: string, description: string, words: string, author: string, license: string, number: int, is_gone: bool, published: string, updated: string, note: string, rating: array{count: int, average: float|null, order: float|null}, saves: int, file: string}
     */
    public function toArray(): array
    {
        return [
            'id'          => $this->id,
            'kind'        => $this->kind,
            'name'        => $this->name,
            'category'    => $this->category,
            'description' => $this->description,
            'words'       => $this->words,
            'author'      => $this->author,
            'license'     => $this->license,
            'number'      => $this->number,
            self::GONE    => $this->isGone,
            'published'   => $this->published,
            'updated'     => $this->updated,
            'note'        => $this->note,
            'rating'      => ['count' => $this->ratings, 'average' => $this->average, 'order' => $this->order],
            'saves'       => $this->saves,
            'file'        => $this->file,
        ];
    }

    /** The same entry, with whether the website still has it. */
    public function gone(bool $isGone): self
    {
        return clone($this, ['isGone' => $isGone]);
    }

    /** A day as `2026-11-22`, or '' for anything else. */
    private static function day(mixed $day): string
    {
        return is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) === 1 && checkdate((int) substr($day, 5, 2), (int) substr($day, 8, 2), (int) substr($day, 0, 4)) ? $day : '';
    }

    private static function count(mixed $count): int
    {
        return is_int($count) && $count >= 0 && $count <= self::MOST_COUNT ? $count : 0;
    }

    /** A score of stars, from 0 to 5, or null for none. */
    private static function score(mixed $score): ?float
    {
        return (is_int($score) || is_float($score)) && $score >= 0 && $score <= 5 ? (float) $score : null;
    }

    /** @param array<array-key, mixed> $data */
    private static function text(array $data, string $key): string
    {
        $text = $data[$key] ?? null;

        return is_string($text) ? VisibleText::withoutStackedMarks(VisibleText::clean(mb_substr(mb_scrub($text, 'UTF-8'), 0, self::LENGTHS[$key], 'UTF-8'))) : '';
    }
}
