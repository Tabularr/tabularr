<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding\Rewrite;

/**
 * The language, name and flags of one container track.
 *
 * As a change, a null field keeps the value the source track has. A track read from a container has
 * every field set but a flag its container left out, which reads as off. A rewrite leaves such a flag
 * out again, because a player takes an Original flag that is written as off to mean a dubbed track.
 * An empty language means the track names none.
 */
final readonly class TrackProperties
{
    public function __construct(
        public ?string $language = null,
        public ?string $name = null,
        public ?bool $default = null,
        public ?bool $enabled = null,
        public ?bool $forced = null,
        public ?bool $hearingImpaired = null,
        public ?bool $visualImpaired = null,
        public ?bool $textDescriptions = null,
        public ?bool $original = null,
        public ?bool $commentary = null,
    ) {}

    /** These properties laid over a base, where each null field takes the base's value. */
    public function over(self $base): self
    {
        return new self(
            $this->language ?? $base->language,
            $this->name ?? $base->name,
            $this->default ?? $base->default,
            $this->enabled ?? $base->enabled,
            $this->forced ?? $base->forced,
            $this->hearingImpaired ?? $base->hearingImpaired,
            $this->visualImpaired ?? $base->visualImpaired,
            $this->textDescriptions ?? $base->textDescriptions,
            $this->original ?? $base->original,
            $this->commentary ?? $base->commentary,
        );
    }

    /** True when no field is set, so the change keeps every property. */
    public function isEmpty(): bool
    {
        return array_filter($this->fields(), static fn(string|bool|null $value): bool => $value !== null) === [];
    }

    /**
     * The fields whose value differs from another set, named as `fields()` names them, where a flag
     * that is not set is the same as one that is off.
     *
     * @return list<string>
     */
    public function differencesFrom(self $other): array
    {
        $theirs = [...$other->fields(), ...$other->flags()];
        $names = [];
        foreach ([...$this->fields(), ...$this->flags()] as $field => $value) {
            if ($value !== $theirs[$field]) {
                $names[] = $field;
            }
        }

        return $names;
    }

    /**
     * The flags by name, with an unset flag read as false.
     *
     * @return array{default: bool, enabled: bool, forced: bool, hearing_impaired: bool, visual_impaired: bool, text_descriptions: bool, original: bool, commentary: bool}
     */
    public function flags(): array
    {
        return [
            'default' => $this->default ?? false,
            'enabled' => $this->enabled ?? true,
            'forced' => $this->forced ?? false,
            'hearing_impaired' => $this->hearingImpaired ?? false,
            'visual_impaired' => $this->visualImpaired ?? false,
            'text_descriptions' => $this->textDescriptions ?? false,
            'original' => $this->original ?? false,
            'commentary' => $this->commentary ?? false,
        ];
    }

    /**
     * The flags a new track of these properties names: Default, Enabled, and Forced, which every
     * Matroska track has a value for, and each other flag that is set.
     *
     * @return array<string, bool>
     */
    public function namedFlags(): array
    {
        $fields = $this->fields();

        return array_filter(
            $this->flags(),
            static fn(string $flag): bool => in_array($flag, ['default', 'enabled', 'forced'], true) || $fields[$flag] !== null,
            ARRAY_FILTER_USE_KEY,
        );
    }

    /** @return array<string, string|bool|null> */
    private function fields(): array
    {
        return [
            'language' => $this->language,
            'name' => $this->name,
            'default' => $this->default,
            'enabled' => $this->enabled,
            'forced' => $this->forced,
            'hearing_impaired' => $this->hearingImpaired,
            'visual_impaired' => $this->visualImpaired,
            'text_descriptions' => $this->textDescriptions,
            'original' => $this->original,
            'commentary' => $this->commentary,
        ];
    }
}
