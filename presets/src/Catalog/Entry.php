<?php

declare(strict_types=1);

namespace PresetSite\Catalog;

use PresetSite\Ratings\Score;

/**
 * A preset as the list counts, narrows, and sorts it. What its card shows is read for the page shown alone.
 */
final readonly class Entry
{
    /**
     * @param bool   $isCommunity Whether a person made it.
     * @param string $since       When it became public, or empty for one that comes with the app.
     * @param string $updated     When its present version became public, or empty for one that comes with the app.
     */
    public function __construct(
        public string $id,
        public Kind $kind,
        public string $name,
        public string $category,
        public Score $score = new Score(),
        public bool $isCommunity = false,
        public string $since = '',
        public string $updated = '',
    ) {}

    /** One that comes with the app, which has no standing. */
    public static function ofTabularr(Preset $preset): self
    {
        return new self($preset->id, $preset->kind, $preset->name, $preset->category);
    }

    /**
     * One a person made.
     *
     * @param array<string, string|int|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) ($row['id'] ?? ''),
            Kind::from((string) ($row['kind'] ?? '')),
            (string) ($row['name'] ?? ''),
            (string) ($row['category'] ?? ''),
            Score::fromRow($row),
            true,
            (string) ($row['public_since'] ?? ''),
            (string) ($row['decided_at'] ?? ''),
        );
    }
}
