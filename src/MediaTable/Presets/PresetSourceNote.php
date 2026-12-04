<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

/**
 * A source for a preset that is being saved, with the config it is the source of.
 *
 * A saved preset keeps the source it was stored with, except through Update, whose note replaces it.
 */
final readonly class PresetSourceNote
{
    /**
     * @param string|null $fingerprint Of the config the source belongs to, or null when the source itself says whether it was changed.
     * @param bool $replaces Whether it replaces the source a saved preset was stored with, as Update's does.
     */
    public function __construct(
        public PresetSource $source,
        private ?string $fingerprint = null,
        public bool $replaces = false,
    ) {}

    /** @param array<array-key, mixed> $config The config the source belongs to. */
    public static function ofConfig(PresetSource $source, array $config): self
    {
        return new self($source, PresetSource::fingerprint($config));
    }

    /**
     * The source of the config that is saved.
     *
     * @param array<array-key, mixed> $config
     */
    public function of(array $config): PresetSource
    {
        return $this->fingerprint === null ? $this->source : $this->source->after($this->fingerprint, $config);
    }
}
