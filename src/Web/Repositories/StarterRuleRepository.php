<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TagSets\TagSet;
use App\Library\TitleTags\TagSets\TagSetRule;

/**
 * The starter Auto Tagging rules: the rules of the Starter Rules tag set that comes with the app,
 * which a person adds one at a time from the Auto Tagging pane or the rule dialog. Each is named by
 * the ID its file gives it, which never changes when a later version renames the starter, so a saved
 * copy follows it, and is listed under the group of its tag. PRESET_TEMPLATES.md "Starter rules"
 * holds the shape.
 *
 * @phpstan-type StarterRule array{id: string, name: string, category: string, description: string, keywords: list<string>, tag: array{label: string, color: string, icon: string}, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<array<string, mixed>>}
 */
final readonly class StarterRuleRepository
{
    /** The id of the included tag set whose rules are the starters. */
    public const string SET = 'starter-rules';

    public function __construct(
        private IncludedTagSets $sets,
    ) {}

    /**
     * Every starter rule, by category and then by name. With no Starter Rules set there are none.
     *
     * @return Result<list<StarterRule>>
     */
    public function listStarters(): Result
    {
        $found = $this->sets->find(self::SET);
        if ($found->isFailure()) {
            return $found;
        }
        $set = $found->getValue()['set'] ?? null;
        $ids = $found->getValue()['rule_ids'] ?? [];
        $starters = $set === null ? [] : array_map(static fn(TagSetRule $rule, int $position): array => self::starter($set, $rule, $ids[$position] ?? ''), $set->rules, array_keys($set->rules));
        usort($starters, static fn(array $a, array $b): int => [$a['category'], $a['name']] <=> [$b['category'], $b['name']]);

        return Result::successWithArray($starters, sprintf('Found %s.', CountFormatter::withNoun(count($starters), 'starter rule', 'starter rules')), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One starter rule by its id, or null when the set holds none by it.
     *
     * @return Result<StarterRule|null>
     */
    public function find(string $id): Result
    {
        $starters = $this->listStarters();
        if ($starters->isFailure()) {
            return $starters;
        }

        $starter = array_find($starters->getValue(), static fn(array $starter): bool => $starter['id'] === $id);

        return $starter === null
            ? Result::success('No starter rule has that ID.', LogLevel::Debug)
            : Result::successWithArray($starter, 'Starter rule found.', LogLevel::Debug);
    }

    /**
     * The id a rule's name gives it, its name in lowercase letters and digits joined by dashes, which a
     * starter whose file gives it no ID of its own takes.
     */
    public static function id(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    }

    /** @return StarterRule */
    private static function starter(TagSet $set, TagSetRule $rule, string $id): array
    {
        $tag = $set->tag($rule->tags[0]);
        $group = $tag?->group === null ? null : $set->group($tag->group);

        return [
            'id'              => $id === '' ? self::id($rule->name) : $id,
            'name'            => $rule->name,
            'category'        => $group->name ?? 'Other',
            'description'     => $rule->description,
            'keywords'        => [],
            'tag'             => ['label' => $tag->label ?? '', 'color' => $tag->color ?? '', 'icon' => $tag->icon ?? ''],
            'assignment_mode' => $rule->assignmentMode,
            'file_match_mode' => $rule->fileMatchMode,
            'file_extensions' => $rule->fileExtensions,
            'conditions'      => $rule->conditions,
        ];
    }
}
