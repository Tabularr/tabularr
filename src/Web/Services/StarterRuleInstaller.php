<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\UnicodeLower;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagRuleConditionValidator;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use App\Library\TitleTags\TitleTagService;
use App\Web\Repositories\StarterRuleRepository;

/**
 * Adds a starter Auto Tagging rule. The rule arrives off, so nothing is tagged until a person
 * looks at its preview and turns it on. Its tag is the one here with the starter's name, brought
 * back when it is archived, or a new one with the starter's color and icon. It keeps a record of
 * the starter, so it follows the starter while nobody changes it.
 *
 * @phpstan-import-type StarterRule from StarterRuleRepository
 */
final readonly class StarterRuleInstaller
{
    public function __construct(
        private StarterRuleRepository $starters,
        private TitleTagRepository $tagRepository,
        private TitleTagService $tags,
        private TitleTagRuleService $rules,
        private TitleTagRuleRepository $ruleRepository,
        private TitleTagRuleConditionValidator $validator,
        private StarterRuleCopyFollow $copies,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Saves the starter as a rule that is off, named after it, with a number when a rule has
     * that name already. Its tag is made or brought back in the rule's own write, so an add
     * that fails changes no tag.
     *
     * @return Result<TitleTagRule>
     */
    public function addRule(string $id): Result
    {
        $found = $this->usableStarter($id);
        if ($found->isFailure()) {
            return $found;
        }
        $starter = $found->getValue();
        $name = $this->freeName($starter['name']);
        if ($name->isFailure()) {
            return $name;
        }

        $saved = $this->rules->save(
            null,
            $name->getValue(),
            false,
            $starter['assignment_mode'],
            $starter['file_match_mode'],
            $starter['file_extensions'],
            $starter['conditions'],
            [],
            fn(): Result => $this->tagFor($starter['tag']),
            $starter['description'],
        );
        if ($saved->isSuccess()) {
            $this->noteCopy($id, $saved->getValue()->id);
        }

        return $saved;
    }

    /**
     * Gives a rule saved just now from a starter, by Add or by Start From in the rule dialog, a record of
     * the starter when the save left it as the starter is. A rule whose record could not be written is the
     * person's own, which the log says.
     */
    public function noteCopy(string $id, int $ruleId): void
    {
        $this->copies->noteCopy($id, $ruleId)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The starter's fields for the rule dialog. Its tag is the id of the one here by that name,
     * with whether it is archived, or 0 with the label, color, and icon that the rule's Save gives
     * a new one. Nothing is made or brought back.
     *
     * @return Result<array{name: string, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<array<string, mixed>>, tag_id: int, tag_archived: bool, tag: array{label: string, color: string, icon: string}}>
     */
    public function fields(string $id): Result
    {
        $starter = $this->usableStarter($id);
        if ($starter->isFailure()) {
            return $starter;
        }
        $wanted = $starter->getValue()['tag'];
        $existing = $this->existingTag($wanted['label']);
        if ($existing->isFailure()) {
            return $existing;
        }

        return Result::successWithArray([
            'name' => $starter->getValue()['name'],
            'assignment_mode' => $starter->getValue()['assignment_mode'],
            'file_match_mode' => $starter->getValue()['file_match_mode'],
            'file_extensions' => $starter->getValue()['file_extensions'],
            'conditions' => $starter->getValue()['conditions'],
            'tag_id' => $existing->getValue()->id ?? 0,
            'tag_archived' => $existing->getValue()->isArchived ?? false,
            'tag' => $wanted,
        ], 'Starter rule read.', LogLevel::Debug);
    }

    /**
     * The starter's tag for a rule being saved: the one here by its name, brought back when it
     * is archived, or a new one with its color and icon. The rule's save calls it inside its own
     * transaction, as {@see TitleTagRuleService::save()} says.
     *
     * @return Result<TitleTag>
     */
    public function tagForSave(string $id): Result
    {
        $starter = $this->usableStarter($id);

        return $starter->isFailure() ? $starter : $this->tagFor($starter->getValue()['tag']);
    }

    /**
     * The description of the starter a new rule is saved from, which the rule keeps, as the same
     * rule imported with the Starter Rules tag set does. A starter this version lacks has none.
     *
     * @return Result<string>
     */
    public function description(string $id): Result
    {
        $starter = $this->starters->find($id);
        if ($starter->isFailure()) {
            return $starter;
        }

        return Result::successWithString($starter->getValue()['description'] ?? '', 'The starter description is read.', LogLevel::Debug);
    }

    /**
     * Whether a rule being saved from a starter holds the starter's archived tag, which its Save
     * brings back. A starter this version lacks holds none.
     *
     * @param list<int> $tagIds
     * @return Result<bool>
     */
    public function holdsArchivedTag(string $id, array $tagIds): Result
    {
        $starter = $this->starters->find($id);
        if ($starter->isFailure()) {
            return $starter;
        }
        $found = $starter->getValue();
        if ($found === null) {
            return Result::successWithBool(false, 'That starter rule is not in this version of Tabularr.', LogLevel::Debug);
        }
        $existing = $this->existingTag($found['tag']['label']);
        if ($existing->isFailure()) {
            return $existing;
        }
        $tag = $existing->getValue();

        return Result::successWithBool($tag instanceof TitleTag && $tag->isArchived && in_array($tag->id, $tagIds, true), 'The starter tag is read.', LogLevel::Debug);
    }

    /**
     * The starter, when this version ships it and can read its conditions, which is checked
     * before any tag is made for it.
     *
     * @return Result<StarterRule>
     */
    private function usableStarter(string $id): Result
    {
        $found = $this->starters->find($id);
        if ($found->isFailure()) {
            return $found;
        }
        $starter = $found->getValue();
        if ($starter === null) {
            return Result::invalidArgumentFailure('That starter rule is not in this version of Tabularr.');
        }
        $valid = $this->validator->validateStored($starter['conditions']);
        if ($valid->isFailure()) {
            return $valid;
        }

        return Result::successWithArray($starter, 'Starter rule found.', LogLevel::Debug);
    }

    /**
     * @return Result<?TitleTag> the tag with this label, whatever its case, archived or not, since
     *         two tags never share a label
     */
    private function existingTag(string $label): Result
    {
        $catalog = $this->tagRepository->listCatalog(true);
        if ($catalog->isFailure()) {
            return $catalog;
        }
        $wanted = UnicodeLower::lower($label);
        foreach ($catalog->getValue() as $usage) {
            if (UnicodeLower::lower($usage->tag->label) === $wanted) {
                return Result::successWithObject($usage->tag, 'The starter uses a tag here.', LogLevel::Debug);
            }
        }

        return Result::successWithNullableObject(null, TitleTag::class, 'No tag here has the name of the starter tag.', LogLevel::Debug);
    }

    /**
     * @param array{label: string, color: string, icon: string} $wanted
     * @return Result<TitleTag>
     */
    private function tagFor(array $wanted): Result
    {
        $existing = $this->existingTag($wanted['label']);
        if ($existing->isFailure()) {
            return $existing;
        }
        $tag = $existing->getValue();
        if ($tag instanceof TitleTag && $tag->isArchived) {
            $restored = $this->tags->setArchived($tag->id, false);
            if ($restored->isFailure()) {
                return $restored;
            }

            return Result::successWithObject($tag, 'The archived starter tag is back.');
        }
        if ($tag instanceof TitleTag) {
            return Result::successWithObject($tag, 'The starter uses a tag here.', LogLevel::Debug);
        }

        return $this->tags->save(null, $wanted['label'], '', $wanted['color'] === '' ? null : $wanted['color'], $wanted['icon'] === '' ? null : $wanted['icon']);
    }

    /** @return Result<string> */
    private function freeName(string $name): Result
    {
        $rules = $this->ruleRepository->listRules();
        if ($rules->isFailure()) {
            return $rules;
        }
        $taken = array_map(static fn(TitleTagRule $rule): string => UnicodeLower::lower($rule->name), $rules->getValue());
        $candidate = $name;
        for ($number = 2; in_array(UnicodeLower::lower($candidate), $taken, true); $number++) {
            $candidate = $name . ' ' . $number;
        }

        return Result::successWithString($candidate, 'A free rule name.', LogLevel::Debug);
    }
}
