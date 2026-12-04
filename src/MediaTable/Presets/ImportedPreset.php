<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

/** A preset file as this version reads it: what it can use, and a note for each part it leaves out. */
final readonly class ImportedPreset
{
    /**
     * @param array<int|string, mixed> $config What a save accepts.
     * @param list<string> $notes
     * @param PresetMaker|null $maker What the file says made it, or null for a file that does not say.
     * @param PresetSource|null $source Where the file says it came from, which nothing here checked.
     * @param string $description What the file says the preset does, which a save of it takes as its description.
     */
    public function __construct(
        public string $kind,
        public string $name,
        public array $config,
        public array $notes,
        public ?PresetMaker $maker,
        public ?PresetSource $source = null,
        public string $description = '',
    ) {}

    /**
     * The shape a builder reads.
     *
     * @return array{name: string, description: string, config: array<int|string, mixed>, notes: list<string>, made_with: string, source: array{id: string, author: string, license: string, number: int, changed: bool, origin: string}|null}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'description' => $this->description, 'config' => $this->config, 'notes' => $this->notes, PresetMaker::KEY => $this->maker?->sentence() ?? '', PresetSource::KEY => $this->source()?->toArray()];
    }

    /** Where it came from. One that lost a part on the way is not the one its author made. */
    public function source(): ?PresetSource
    {
        return $this->notes === [] ? $this->source : $this->source?->changed();
    }
}
