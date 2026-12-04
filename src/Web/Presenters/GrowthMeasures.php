<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;

/**
 * The measures a growth chart switches between, titles, files, and storage, and how a person
 * reads a value of each.
 */
final readonly class GrowthMeasures
{
    /** Each measure's slot in a bucket, in the order its switch shows them. */
    public const array SLOTS = ['titles' => 0, 'files' => 1, 'size' => 2];

    public const array TITLES = ['title', 'titles'];
    public const array ALBUMS = ['album', 'albums'];

    /**
     * @param \Closure(int): string $formatBytes
     * @param array{0: string, 1: string} $titleNoun a title's noun, singular and plural
     */
    public function __construct(
        private \Closure $formatBytes,
        private array $titleNoun = self::TITLES,
    ) {}

    /** A measure's name on its switch. */
    public function label(string $measure): string
    {
        return match ($measure) {
            'files' => 'Files',
            'size' => 'Storage',
            default => ucfirst($this->titleNoun[1]),
        };
    }

    /**
     * Every measure's name, keyed by measure.
     *
     * @return array<string, string>
     */
    public function labels(): array
    {
        $labels = [];
        foreach (array_keys(self::SLOTS) as $measure) {
            $labels[$measure] = $this->label($measure);
        }

        return $labels;
    }

    /** A value of a measure as a person reads it: `1,412 titles`, `9 files`, or `6.8 TB`. */
    public function text(string $measure, int $value): string
    {
        return match ($measure) {
            'files' => CountFormatter::withNoun($value, 'file', 'files'),
            'size' => ($this->formatBytes)($value),
            default => CountFormatter::withNoun($value, ...$this->titleNoun),
        };
    }
}
