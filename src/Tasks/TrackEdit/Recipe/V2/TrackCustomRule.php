<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\TrackCondition;
use App\Tasks\TrackEdit\Recipe\TrackConditionGroup;
use App\Tasks\TrackEdit\Recipe\TrackEdits;
use App\Tasks\TrackEdit\TrackFlagEdit;

/**
 * One custom rule: a condition tree and the edits it makes to every track that matches. A
 * Before rule reads source values and wins a property it sets over the standard rules. An
 * After rule reads their result and overwrites it.
 *
 * Built through {@see TrackRecipeV2Factory}.
 */
final readonly class TrackCustomRule
{
    public function __construct(
        public string $id,
        public bool $enabled,
        public TrackConditionGroup $match,
        public TrackEdits $edits,
        public CustomRuleTiming $timing = CustomRuleTiming::Before,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'enabled' => $this->enabled,
            'timing' => $this->timing->value,
            'match' => self::groupToArray($this->match),
            'edits' => self::editsToArray($this->edits),
        ];
    }

    /** @return array<string, mixed> */
    private static function groupToArray(TrackConditionGroup $group): array
    {
        $children = [];
        foreach ($group->children as $child) {
            $children[] = $child instanceof TrackConditionGroup ? self::groupToArray($child) : self::conditionToArray($child);
        }

        return [
            'kind' => 'group',
            'combinator' => $group->combinator,
            'negated' => $group->negated,
            'children' => $children,
        ];
    }

    /** @return array<string, mixed> */
    private static function conditionToArray(TrackCondition $condition): array
    {
        $out = ['kind' => 'condition', 'field' => $condition->field, 'operator' => $condition->operator];
        if ($condition->value !== null) {
            $out['value'] = $condition->value;
        }

        return $out;
    }

    /**
     * The stored edits. An operation on leave stores no value, and only flags that are not
     * on leave are stored.
     *
     * @return array<string, mixed>
     */
    private static function editsToArray(TrackEdits $edits): array
    {
        $flags = [];
        foreach ($edits->flags as $name => $edit) {
            if ($edit !== TrackFlagEdit::Leave) {
                $flags[$name] = $edit->value;
            }
        }

        return [
            'disposition' => $edits->disposition,
            'language' => self::operationToArray($edits->languageOperation, $edits->languageValue),
            'base_title' => self::operationToArray($edits->baseTitleOperation, $edits->baseTitleValue),
            'title_transforms' => $edits->titleTransforms,
            'flags' => $flags,
        ];
    }

    /** @return array<string, string> */
    private static function operationToArray(string $operation, ?string $value): array
    {
        return $value === null ? ['operation' => $operation] : ['operation' => $operation, 'value' => $value];
    }
}
