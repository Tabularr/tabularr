<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Library\TitleTags\Models\TagGroup;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\MediaTable\Presets\PresetNote;

/**
 * Writes a tag set of the tags and rules a person picks on the Title Tags page.
 *
 * A picked rule brings the tags it gives, and a tag brings its group. The links, sends, policies,
 * and switches of the library stay out, because the format has no place for them. A rule that reads
 * what only this library has, such as a library or the tags here, is left out and named, and
 * {@see TagSetFileReader} reads the file before it is handed out, so Export never writes a set that
 * Import refuses.
 *
 * @phpstan-import-type TagSetFileArray from TagSetFile
 */
final readonly class TagSetExporter
{
    public function __construct(
        private TitleTagRepository $tags,
        private TagGroupRepository $groups,
        private TitleTagRuleRepository $rules,
        private TagSetFileReader $reader = new TagSetFileReader(),
    ) {}

    /**
     * @param list<int> $tagIds
     * @param list<int> $ruleIds
     * @return Result<array{file: TagSetFileArray, notes: list<string>}>
     */
    public function export(string $name, array $tagIds, array $ruleIds): Result
    {
        $name = trim($name);
        if ($name === '') {
            return self::refuse('Give the tag set a name.');
        }
        $catalog = $this->tags->listCatalog(true);
        if ($catalog->isFailure()) {
            return $catalog;
        }
        $groups = $this->groups->listGroups();
        if ($groups->isFailure()) {
            return $groups;
        }
        $rules = $this->rules->listRules();
        if ($rules->isFailure()) {
            return $rules;
        }
        /** @var array<int, TitleTag> $tagsById */
        $tagsById = [];
        foreach ($catalog->getValue() as $usage) {
            $tagsById[$usage->tag->id] = $usage->tag;
        }
        $pickedRules = array_values(array_filter($rules->getValue(), static fn(TitleTagRule $rule): bool => in_array($rule->id, $ruleIds, true)));
        $notes = [];
        $kept = [];
        $keys = new TagSetKeys();
        foreach ($pickedRules as $rule) {
            $alone = $this->read($name, [$rule], array_values(array_filter($tagsById, static fn(TitleTag $tag): bool => in_array($tag->id, $rule->tagIds, true))), $groups->getValue(), new TagSetKeys());
            if ($alone->isFailure()) {
                $notes[] = 'The rule ' . PresetNote::quote($rule->name) . ' was left out. ' . self::reason(ReaderMessage::of($alone));
                continue;
            }
            $kept[] = $rule;
        }
        $wanted = array_unique([...$tagIds, ...array_merge([], ...array_map(static fn(TitleTagRule $rule): array => $rule->tagIds, $kept))]);
        $pickedTags = array_values(array_filter($tagsById, static fn(TitleTag $tag): bool => in_array($tag->id, $wanted, true)));
        if ($pickedTags === []) {
            return self::refuse($notes === [] ? 'Pick at least one tag or rule.' : $notes[0]);
        }
        $read = $this->read($name, $kept, $pickedTags, $groups->getValue(), $keys);
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(
            ['file' => TagSetFile::of($read->getValue()), 'notes' => $notes],
            'Exported a tag set of ' . count($pickedTags) . ' tags and ' . count($kept) . ' rules.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The set of some tags and rules, as the reader takes it.
     *
     * @param list<TitleTagRule> $rules
     * @param list<TitleTag> $tags
     * @param list<TagGroup> $groups
     * @return Result<TagSet>
     */
    private function read(string $name, array $rules, array $tags, array $groups, TagSetKeys $keys): Result
    {
        $usedGroups = array_values(array_filter($groups, static fn(TagGroup $group): bool => array_any($tags, static fn(TitleTag $tag): bool => $tag->groupId === $group->id)));
        $set = new TagSet(
            $name,
            array_map(static fn(TagGroup $group): TagSetGroup => new TagSetGroup($keys->group($group->id, $group->name), $group->name, $group->color, $group->icon), $usedGroups),
            array_map(static fn(TitleTag $tag): TagSetTag => new TagSetTag(
                $keys->tag($tag->id, $tag->label),
                $tag->label,
                $tag->description,
                $tag->color,
                $tag->icon,
                $tag->groupId === null ? null : $keys->group($tag->groupId, ''),
                $tag->followGroupColor,
                $tag->followGroupIcon,
                $tag->showInMediaPanel,
            ), $tags),
            array_map(static fn(TitleTagRule $rule): TagSetRule => new TagSetRule(
                $rule->name,
                $rule->description,
                array_values(array_map(static fn(int $id): string => $keys->tag($id, ''), array_filter($rule->tagIds, static fn(int $id): bool => array_any($tags, static fn(TitleTag $tag): bool => $tag->id === $id)))),
                $rule->assignmentMode,
                $rule->fileMatchMode,
                array_map(static fn(array $condition): array => array_diff_key($condition, ['id' => true]), $rule->conditions),
                $rule->fileExtensions,
            ), $rules),
        );

        return $this->reader->read(TagSetFile::json($set));
    }

    /** A reader's refusal of a set of one rule, which names the rule as Rule 1, as said of that rule. */
    private static function reason(string $message): string
    {
        return (string) preg_replace(['/^Rule 1, condition (\d+) /', '/^Rule 1: /', '/^Rule 1 /'], ['Its condition $1 ', '', 'It '], $message, 1);
    }

    /** @return Result<never> */
    private static function refuse(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
