<?php

declare(strict_types=1);

namespace PresetSite\Preview;

use App\Core\Utils\Cast;
use App\Library\TitleTags\TagSets\TagSet;
use App\Library\TitleTags\TagSets\TagSetRule;
use App\Library\TitleTags\TagSets\TagSetTag;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use PresetSite\Catalog\Kind;
use PresetSite\Catalog\Preset;

/**
 * What a preset's page says of its config in words: its columns, its rules, and the names a search
 * finds it by.
 *
 * @phpstan-import-type RuleArray from Preset
 * @phpstan-import-type ColumnArray from Preset
 * @phpstan-type FactsArray array{columns: list<ColumnArray>, rules: list<RuleArray>, fields: list<string>}
 */
final readonly class PresetFacts
{
    public function __construct(
        private RuleWords $words,
    ) {}

    /**
     * @param array<int|string, mixed> $config
     * @return FactsArray
     */
    public function of(Kind $kind, array $config): array
    {
        $columns = [];
        $rules   = [];
        if ($kind === Kind::Column) {
            foreach ($config as $column) {
                $column = Cast::toStringKeyedArray($column);
                if (($column['enabled'] ?? false) === true) {
                    $columns[] = ['label' => Cast::toString($column['label'] ?? ''), 'group' => MediaColumnReferenceCatalog::groupLabel(explode('.', Cast::toString($column['key'] ?? ''))[0])];
                }
            }
        } elseif ($kind === Kind::Filter) {
            $rules = $this->words->rules(array_values(array_map(Cast::toStringKeyedArray(...), Cast::toList($config['rules'] ?? []))));
        }

        return [
            'columns' => $columns,
            'rules'   => $rules,
            'fields'  => match ($kind) {
                Kind::Column => array_column($columns, 'label'),
                Kind::Filter => array_column($rules, 'field'),
                Kind::Style  => $this->styledFields($config),
                Kind::TagSet => [],
            },
        ];
    }

    /**
     * What a tag set's page says of it: each tag with its group, and each rule with the tags it gives.
     *
     * @return FactsArray
     */
    public function ofTagSet(TagSet $set): array
    {
        $labels = [];
        foreach ($set->tags as $tag) {
            $labels[$tag->key] = $tag->label;
        }
        $columns = array_map(static fn(TagSetTag $tag): array => [
            'label' => $tag->label,
            'group' => $tag->group === null ? 'No group' : $set->group($tag->group)->name ?? 'No group',
        ], $set->tags);
        $rules = array_map(static fn(TagSetRule $rule): array => [
            'field'    => $rule->name,
            'operator' => 'gives',
            'values'   => implode(', ', array_map(static fn(string $key): string => $labels[$key] ?? $key, $rule->tags)),
            'join'     => '',
        ], $set->rules);

        return ['columns' => $columns, 'rules' => $rules, 'fields' => [...array_column($columns, 'label'), ...array_column($rules, 'field')]];
    }

    /**
     * @param array<int|string, mixed> $config
     * @return list<string>
     */
    private function styledFields(array $config): array
    {
        $names = [];
        foreach (Cast::toList($config['styles'] ?? []) as $style) {
            foreach (Cast::toList(Cast::toStringKeyedArray($style)['columns'] ?? []) as $column) {
                $column  = Cast::toStringKeyedArray($column);
                $names[] = $this->words->field(Cast::toString($column['source'] ?? ''), Cast::toString($column['field'] ?? ''));
            }
        }

        return array_values(array_unique($names));
    }
}
