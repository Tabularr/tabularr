<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

use App\MediaTable\Presets\PresetMaker;
use App\MediaTable\Presets\PresetSource;

/**
 * A tag set as {@see TagSetFileReader} reads it: tags with their groups and looks, and the Auto
 * Tagging rules that fill them. It holds nothing that names a connection, a link, a send, a safety
 * policy, or a library, because the reader refuses a file that does.
 *
 * @phpstan-type TagSetConfig array{groups: list<array{key: string, name: string, color: string, icon: string}>, tags: list<array{key: string, label: string, description: string, color: string, icon: string, group: string, follow_group_color: bool, follow_group_icon: bool, media_panel: bool}>, rules: list<array{name: string, description: string, tags: list<string>, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<array<string, mixed>>}>}
 */
final readonly class TagSet
{
    /**
     * @param list<TagSetGroup> $groups
     * @param list<TagSetTag> $tags
     * @param list<TagSetRule> $rules
     */
    public function __construct(
        public string $name,
        public array $groups,
        public array $tags,
        public array $rules,
        public ?PresetMaker $maker = null,
        public ?PresetSource $source = null,
    ) {}

    /** @return TagSetConfig */
    public function config(): array
    {
        return [
            'groups' => array_map(static fn(TagSetGroup $group): array => $group->toArray(), $this->groups),
            'tags'   => array_map(static fn(TagSetTag $tag): array => $tag->toArray(), $this->tags),
            'rules'  => array_map(static fn(TagSetRule $rule): array => $rule->toArray(), $this->rules),
        ];
    }

    public function tag(string $key): ?TagSetTag
    {
        return array_find($this->tags, static fn(TagSetTag $tag): bool => $tag->key === $key);
    }

    public function group(string $key): ?TagSetGroup
    {
        return array_find($this->groups, static fn(TagSetGroup $group): bool => $group->key === $key);
    }
}
