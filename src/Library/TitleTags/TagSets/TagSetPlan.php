<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

/**
 * What importing a tag set adds here, which the import review shows before anything is saved.
 *
 * @phpstan-type PlanArray array{name: string, groups: list<array{key: string, name: string, color: string, icon: string, here: bool}>, tags: list<array{key: string, label: string, description: string, color: string, icon: string, group: string, media_panel: bool, taken: array{label: string, color: string, icon: string, archived: bool}|null, rename: string}>, rules: list<array{name: string, saved_as: string, description: string, tags: list<string>, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<array<string, mixed>>}>}
 */
final readonly class TagSetPlan
{
    /**
     * @param list<TagSetPlannedGroup> $groups
     * @param list<TagSetPlannedTag> $tags
     * @param list<TagSetPlannedRule> $rules
     */
    public function __construct(
        public TagSet $set,
        public array $groups,
        public array $tags,
        public array $rules,
    ) {}

    /** The tags whose names are taken here, which need Use Yours or Rename. */
    public function takenCount(): int
    {
        return count(array_filter($this->tags, static fn(TagSetPlannedTag $tag): bool => $tag->taken !== null));
    }

    /** @return PlanArray */
    public function toArray(): array
    {
        $groupNames = [];
        foreach ($this->set->groups as $group) {
            $groupNames[$group->key] = $group->name;
        }

        return [
            'name'   => $this->set->name,
            'groups' => array_map(static fn(TagSetPlannedGroup $planned): array => $planned->group->toArray() + ['here' => $planned->here !== null], $this->groups),
            'tags'   => array_map(static fn(TagSetPlannedTag $planned): array => [
                'key'         => $planned->tag->key,
                'label'       => $planned->tag->label,
                'description' => $planned->tag->description,
                'color'       => $planned->tag->color ?? '',
                'icon'        => $planned->tag->icon ?? '',
                'group'       => $planned->tag->group === null ? '' : $groupNames[$planned->tag->group] ?? '',
                'media_panel' => $planned->tag->showInMediaPanel,
                'taken'       => $planned->taken === null ? null : [
                    'label'    => $planned->taken->label,
                    'color'    => $planned->taken->color ?? '',
                    'icon'     => $planned->taken->icon ?? '',
                    'archived' => $planned->taken->isArchived,
                ],
                'rename'      => $planned->rename,
            ], $this->tags),
            'rules'  => array_map(static fn(TagSetPlannedRule $planned): array => ['saved_as' => $planned->savedAs] + $planned->rule->toArray(), $this->rules),
        ];
    }
}
