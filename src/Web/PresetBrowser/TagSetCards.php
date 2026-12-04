<?php

declare(strict_types=1);

namespace App\Web\PresetBrowser;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\ListWords;
use App\Library\TitleTags\TagSets\TagSet;
use App\Library\TitleTags\TagSets\TagSetFile;
use App\Library\TitleTags\TagSets\TagSetRule;
use App\Library\TitleTags\TagSets\TagSetTag;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Services\FilterRuleText;

/**
 * What the preset browser shows of a checked tag set: its tags as chips and what it holds on a card,
 * and each tag with the rules that give it in its details. Every rule of a set arrives off.
 *
 * @phpstan-type Chip array{label: string, color: string, icon: string, description: string}
 * @phpstan-type TagSetCard array{size: int, columns: list<string>, marks: list<never>, marked: int, rules: list<never>, headers: list<never>, tags: list<Chip>, summary: string}
 * @phpstan-type TagSetDetails array{size: int, columns: list<string>, marks: list<never>, rules: list<never>, also: string, headers: list<never>, lines: list<never>, tags: list<array{label: string, color: string, icon: string, description: string, group: string, rules: list<array{name: string, when: string, mode: string}>}>, file: string}
 */
final class TagSetCards
{
    private function __construct() {}

    /** @return TagSetCard */
    public static function card(TagSet $set): array
    {
        $groups = array_values(array_unique(array_filter(array_map(static fn(TagSetTag $tag): string => $set->group($tag->group ?? '')->name ?? '', $set->tags))));
        $summary = CountFormatter::withNoun(count($set->tags), 'tag', 'tags')
            . ($groups === [] ? '' : ' in ' . ListWords::joined($groups))
            . ', ' . CountFormatter::withNoun(count($set->rules), 'rule', 'rules') . (count($set->rules) === 0 ? '' : ', which arrive turned off');

        return [
            'size'    => count($set->tags),
            'columns' => array_values(array_unique([...array_map(static fn(TagSetTag $tag): string => $tag->label, $set->tags), ...$groups, ...array_map(static fn(TagSetRule $rule): string => $rule->name, $set->rules)])),
            'marks'   => [],
            'marked'  => 0,
            'rules'   => [],
            'headers' => [],
            'tags'    => array_map(static fn(TagSetTag $tag): array => self::chip($set, $tag), $set->tags),
            'summary' => $summary,
        ];
    }

    /**
     * The details of a set, with its file as it came, or as this version writes it when none is given.
     *
     * @return TagSetDetails
     */
    public static function details(TagSet $set, LibraryVocabulary $vocabulary, ?string $file = null): array
    {
        $card = self::card($set);
        $tags = array_map(static fn(TagSetTag $tag): array => self::chip($set, $tag) + [
            'group' => $set->group($tag->group ?? '')->name ?? '',
            'rules' => array_values(array_map(static fn(TagSetRule $rule): array => [
                'name' => $rule->name,
                'when' => self::when($rule, $vocabulary),
                'mode' => $rule->assignmentMode === 'maintain' ? 'Takes the tag off when the title stops matching.' : 'Leaves the tag on.',
            ], array_filter($set->rules, static fn(TagSetRule $rule): bool => in_array($tag->key, $rule->tags, true)))),
        ], $set->tags);

        return [
            'size'    => $card['size'],
            'columns' => $card['columns'],
            'marks'   => [],
            'rules'   => [],
            'also'    => '',
            'headers' => [],
            'lines'   => [],
            'tags'    => $tags,
            'file'    => $file ?? Json::encodeValue(TagSetFile::of($set), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?? '',
        ];
    }

    /**
     * A tag as its chip draws it, with its group's color and icon where it follows them.
     *
     * @return Chip
     */
    private static function chip(TagSet $set, TagSetTag $tag): array
    {
        $group = $set->group($tag->group ?? '');

        return [
            'label'       => $tag->label,
            'color'       => ($tag->followGroupColor ? $group?->color : $tag->color) ?? '',
            'icon'        => ($tag->followGroupIcon ? $group?->icon : $tag->icon) ?? '',
            'description' => $tag->description,
        ];
    }

    /** The conditions of a rule that are on, joined by their And and Or. */
    private static function when(TagSetRule $rule, LibraryVocabulary $vocabulary): string
    {
        $text = '';
        $connector = '';
        foreach ($rule->conditions as $condition) {
            if (($condition['enabled'] ?? true) === false) {
                continue;
            }
            $text .= ($text === '' ? '' : ' ' . $connector . ' ') . FilterRuleText::describe($condition, $vocabulary);
            $connector = ($condition['connector'] ?? 'and') === 'or' ? 'or' : 'and';
        }

        return $text;
    }
}
