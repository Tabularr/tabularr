<?php

declare(strict_types=1);

namespace PresetSite\Drawings;

use PresetSite\Catalog\Drawing;
use PresetSite\Catalog\Kind;

/**
 * A preset as the drawing process answered it: what Import keeps of it, as a file, and how it looks.
 */
final readonly class DrawnPreset
{
    /** More than any preset of the app's own takes, and less than a row of the database holds. */
    private const int MAX_DRAWN_BYTES = 3_145_728;

    /**
     * @param string                $madeWith What the file says made it, as a page names it, or empty.
     * @param array<string, mixed>  $facts    What its page says of it in words.
     * @param array<string, string> $drawings Each drawing's HTML by its name.
     * @param list<string>          $notes    What Import leaves out of it, as sentences.
     */
    public function __construct(
        public Kind $kind,
        public string $name,
        public string $json,
        public string $madeWith,
        public array $facts,
        public array $drawings,
        public array $notes = [],
    ) {}

    /** What its page says of it, as the database keeps it. */
    public function factsJson(): string
    {
        return json_encode($this->facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The preset of an answer, a sentence when it is too large to show, or null when the answer is no preset.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromAnswer(array $data): self|string|null
    {
        $kind     = is_string($data['kind'] ?? null) ? Kind::tryFrom($data['kind']) : null;
        $texts    = [];
        $drawings = [];
        foreach (['name', 'json', 'made_with'] as $key) {
            $texts[$key] = is_string($data[$key] ?? null) ? $data[$key] : null;
        }
        foreach (is_array($data['drawings'] ?? null) ? $data['drawings'] : [] as $name => $html) {
            if (is_string($name) && is_string($html) && Drawing::tryFrom($name) !== null) {
                $drawings[$name] = $html;
            }
        }
        $facts = [];
        foreach (is_array($data['facts'] ?? null) ? $data['facts'] : [] as $key => $fact) {
            $facts[(string) $key] = $fact;
        }
        if ($kind === null || $texts['name'] === null || $texts['json'] === null || $texts['made_with'] === null || !isset($drawings[Drawing::Table->value], $drawings[Drawing::Card->value])) {
            return null;
        }
        if (array_sum(array_map(strlen(...), $drawings)) > self::MAX_DRAWN_BYTES) {
            return 'Its preview is too large to show. Use fewer columns.';
        }

        $notes = array_values(array_filter(is_array($data['notes'] ?? null) ? $data['notes'] : [], is_string(...)));

        return new self($kind, $texts['name'], $texts['json'], $texts['made_with'], $facts, $drawings, $notes);
    }
}
