<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

/**
 * One group of a tag set, with its color and icon. A set carries no join filters, because those
 * decide which app tags join a group as a sync brings them in.
 */
final readonly class TagSetGroup
{
    public function __construct(
        public string $key,
        public string $name,
        public ?string $color,
        public ?string $icon,
    ) {}

    /** @return array{key: string, name: string, color: string, icon: string} */
    public function toArray(): array
    {
        return ['key' => $this->key, 'name' => $this->name, 'color' => $this->color ?? '', 'icon' => $this->icon ?? ''];
    }
}
