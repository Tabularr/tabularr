<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\UnicodeLower;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Models\TagGroup;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\Sync\TagFilterSet;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use App\Library\TitleTags\TitleTagService;
use App\MediaTable\Presets\PresetNote;

/**
 * Adds a tag set to this library: its groups, its tags, and its rules, all off.
 *
 * {@see plan()} says what an import adds and which tag names are taken here, and writes nothing.
 * {@see apply()} takes the person's choice for each taken name, Use Yours, which gives the set's rules the tag here, or Rename
 * the set's, and adds everything in one transaction, so a refusal leaves nothing behind. A group of
 * the same name is the one here. A rule whose name is taken gets a number. Nothing is tagged, sent,
 * or linked: a rule waits off until a person turns it on, and a tag reaches an app through a link
 * the person makes.
 */
final readonly class TagSetImporter
{
    public const string USE_YOURS = 'yours';
    public const string RENAME = 'rename';

    public function __construct(
        private TitleTagRepository $tagRepository,
        private TitleTagService $tags,
        private TagGroupRepository $groupRepository,
        private TitleTagRuleRepository $ruleRepository,
        private MediaWriteTransaction $transaction,
    ) {}

    /** @return Result<TagSetPlan> */
    public function plan(TagSet $set): Result
    {
        $here = $this->here();
        if ($here->isFailure()) {
            return $here;
        }
        ['tags' => $tags, 'groups' => $groups, 'rules' => $rules] = $here->getValue();
        $names = array_map(static fn(TitleTagRule $rule): string => self::ruleName($rule->name), $rules);
        $setLabels = array_map(static fn(TagSetTag $tag): string => TitleTagService::normalizeLabel($tag->label), $set->tags);
        $planned = [];
        foreach ($set->rules as $rule) {
            $savedAs = self::freeName($rule->name, $names);
            $names[] = self::ruleName($savedAs);
            $planned[] = new TagSetPlannedRule($rule, $savedAs);
        }

        return Result::successWithObject(new TagSetPlan(
            $set,
            array_map(static fn(TagSetGroup $group): TagSetPlannedGroup => new TagSetPlannedGroup($group, $groups[TitleTagService::normalizeLabel($group->name)] ?? null), $set->groups),
            array_map(static function (TagSetTag $tag) use ($tags, $setLabels): TagSetPlannedTag {
                $taken = $tags[TitleTagService::normalizeLabel($tag->label)] ?? null;

                return new TagSetPlannedTag($tag, $taken, $taken === null ? '' : self::freeLabel($tag->label, [...array_keys($tags), ...$setLabels]));
            }, $set->tags),
            $planned,
        ), 'Planned the import of a tag set.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds the set. Each tag whose name is taken here needs a choice: `yours`, or `rename` with
     * the label it takes.
     *
     * @param array<string, array{choice: string, label?: string}> $choices by the key of the set's tag
     * @return Result<TagSetImported>
     */
    public function apply(TagSet $set, array $choices): Result
    {
        $outcome = $this->transaction->run(fn(): Result => $this->add($set, $choices));
        if (!$outcome instanceof Result) {
            return Result::databaseFailure('The tag set could not be added.')->withCategory(LogCategory::forClass(self::class));
        }

        return $outcome;
    }

    /**
     * @param array<string, array{choice: string, label?: string}> $choices
     * @return Result<TagSetImported>
     */
    private function add(TagSet $set, array $choices): Result
    {
        $here = $this->here();
        if ($here->isFailure()) {
            return $here;
        }
        ['tags' => $tags, 'groups' => $groups, 'rules' => $rules] = $here->getValue();
        $labels = self::finalLabels($set, $choices, $tags);
        if ($labels instanceof TagSetProblem) {
            return self::refuse($labels->message);
        }
        $groupIds = [];
        $addedGroups = 0;
        foreach ($set->groups as $group) {
            $found = $groups[TitleTagService::normalizeLabel($group->name)] ?? null;
            if ($found !== null) {
                $groupIds[$group->key] = $found->id;
                continue;
            }
            $created = $this->groupRepository->create($group->name, TitleTagService::normalizeLabel($group->name), $group->color, Json::encodeValue(TagFilterSet::empty()->toArray()) ?? '[]', $group->icon);
            if ($created->isFailure()) {
                return $created;
            }
            $groupIds[$group->key] = $created->getValue();
            $addedGroups++;
        }
        $tagIds = [];
        $merged = 0;
        foreach ($set->tags as $tag) {
            $label = $labels[$tag->key];
            if ($label === null) {
                $tagIds[$tag->key] = $tags[TitleTagService::normalizeLabel($tag->label)]->id;
                $merged++;
                continue;
            }
            $saved = $this->tags->save(null, $label, $tag->description, $tag->color, $tag->icon, 0, null, $tag->followGroupColor, $tag->followGroupIcon, $tag->showInMediaPanel);
            if ($saved->isFailure()) {
                return $saved;
            }
            $tagIds[$tag->key] = $saved->getValue()->id;
            $groupId = $tag->group === null ? null : $groupIds[$tag->group] ?? null;
            if ($groupId !== null) {
                $grouped = $this->groupRepository->assignTags([$saved->getValue()->id], $groupId);
                if ($grouped->isFailure()) {
                    return $grouped;
                }
            }
        }
        $names = array_map(static fn(TitleTagRule $rule): string => self::ruleName($rule->name), $rules);
        $ruleIds = [];
        foreach ($set->rules as $rule) {
            $name = self::freeName($rule->name, $names);
            $names[] = self::ruleName($name);
            $row = $this->ruleRepository->saveRow(null, $name, self::ruleName($name), false, $rule->assignmentMode, $rule->fileMatchMode, $rule->fileExtensions, TitleTagRuleService::normalizeConditions($rule->conditions), $rule->description);
            if ($row->isFailure()) {
                return $row;
            }
            $outputs = $this->ruleRepository->replaceOutputTags($row->getValue(), array_values(array_unique(array_map(static fn(string $key): int => $tagIds[$key], $rule->tags))));
            if ($outputs->isFailure()) {
                return $outputs;
            }
            $ruleIds[] = $row->getValue();
        }
        $imported = new TagSetImported($ruleIds, count($set->tags) - $merged, $merged, $addedGroups);

        return Result::successWithObject($imported, $imported->sentence(), LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The label each tag of the set is added by, or null for a tag merged into the one here.
     *
     * @param array<string, array{choice: string, label?: string}> $choices
     * @param array<string, TitleTag> $tags the tags here, by normalized label
     * @return array<string, string|null>|TagSetProblem
     */
    private static function finalLabels(TagSet $set, array $choices, array $tags): array|TagSetProblem
    {
        $labels = [];
        $added = [];
        foreach ($set->tags as $tag) {
            $taken = $tags[TitleTagService::normalizeLabel($tag->label)] ?? null;
            $choice = $choices[$tag->key] ?? null;
            if ($taken === null && ($choice === null || $choice['choice'] === self::USE_YOURS)) {
                $label = $tag->label;
            } elseif ($taken !== null && $choice === null) {
                return new TagSetProblem(PresetNote::quote($tag->label) . NameMark::fromStars(' is a tag here. Choose *Use Yours* or *Rename* for it.'));
            } elseif ($choice['choice'] === self::USE_YOURS) {
                $labels[$tag->key] = null;
                continue;
            } elseif ($choice['choice'] === self::RENAME) {
                $label = trim($choice['label'] ?? '');
                if ($label === '') {
                    return new TagSetProblem('Give ' . PresetNote::quote($tag->label) . ' a new name.');
                }
                if (isset($tags[TitleTagService::normalizeLabel($label)])) {
                    return new TagSetProblem(PresetNote::quote($label) . ' is a tag here too. Choose another name for ' . PresetNote::quote($tag->label) . '.');
                }
            } else {
                return new TagSetProblem(NameMark::fromStars('Choose *Use Yours* or *Rename* for ') . PresetNote::quote($tag->label) . '.');
            }
            $normalized = TitleTagService::normalizeLabel($label);
            if (isset($added[$normalized])) {
                return new TagSetProblem('Two tags of the set would be named ' . PresetNote::quote($label) . '. Choose another name for one.');
            }
            $added[$normalized] = true;
            $labels[$tag->key] = $label;
        }

        return $labels;
    }

    /** @return Result<array{tags: array<string, TitleTag>, groups: array<string, TagGroup>, rules: list<TitleTagRule>}> */
    private function here(): Result
    {
        $catalog = $this->tagRepository->listCatalog(true);
        if ($catalog->isFailure()) {
            return $catalog;
        }
        $groups = $this->groupRepository->listGroups();
        if ($groups->isFailure()) {
            return $groups;
        }
        $rules = $this->ruleRepository->listRules();
        if ($rules->isFailure()) {
            return $rules;
        }
        $tags = [];
        foreach ($catalog->getValue() as $usage) {
            $tags[$usage->tag->labelNormalized] = $usage->tag;
        }
        $byName = [];
        foreach ($groups->getValue() as $group) {
            $byName[$group->nameNormalized] = $group;
        }

        return Result::successWithArray(['tags' => $tags, 'groups' => $byName, 'rules' => $rules->getValue()], 'Read the tags, groups, and rules here.', LogLevel::Debug);
    }

    /** A rule's name as names are compared, as a rule's save stores it. */
    private static function ruleName(string $name): string
    {
        return UnicodeLower::lower(preg_replace('/\s+/u', ' ', $name) ?? $name);
    }

    /**
     * The name with a number when a rule has it, cut so the number fits.
     *
     * @param list<string> $taken compared as {@see ruleName()} makes them
     */
    private static function freeName(string $name, array $taken): string
    {
        $candidate = $name;
        for ($number = 2; in_array(self::ruleName($candidate), $taken, true); $number++) {
            $candidate = mb_substr($name, 0, TagSetFileReader::RULE_NAME_LENGTH - strlen(' ' . $number)) . ' ' . $number;
        }

        return $candidate;
    }

    /**
     * The label a taken tag is offered under: the label with the first number no tag has.
     *
     * @param list<string> $taken normalized labels
     */
    private static function freeLabel(string $label, array $taken): string
    {
        for ($number = 2; ; $number++) {
            $candidate = mb_substr($label, 0, SettingsRegistry::TITLE_TAG_LABEL_MAX_LENGTH - strlen(' ' . $number)) . ' ' . $number;
            if (!in_array(TitleTagService::normalizeLabel($candidate), $taken, true)) {
                return $candidate;
            }
        }
    }

    /** @return Result<never> */
    private static function refuse(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
