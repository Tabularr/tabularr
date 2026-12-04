<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

/**
 * One tag of a tag set: its label, its looks, its group, and whether the Media Panel shows it.
 * `key` names it inside the set alone, so a rename on import leaves the set's rules pointing at it.
 */
final readonly class TagSetTag
{
    public function __construct(
        public string $key,
        public string $label,
        public string $description,
        public ?string $color,
        public ?string $icon,
        public ?string $group,
        public bool $followGroupColor,
        public bool $followGroupIcon,
        public bool $showInMediaPanel,
    ) {}

    /** @return array{key: string, label: string, description: string, color: string, icon: string, group: string, follow_group_color: bool, follow_group_icon: bool, media_panel: bool} */
    public function toArray(): array
    {
        return [
            'key'                => $this->key,
            'label'              => $this->label,
            'description'        => $this->description,
            'color'              => $this->color ?? '',
            'icon'               => $this->icon ?? '',
            'group'              => $this->group ?? '',
            'follow_group_color' => $this->followGroupColor,
            'follow_group_icon'  => $this->followGroupIcon,
            'media_panel'        => $this->showInMediaPanel,
        ];
    }
}
