<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Library\TitleTags\TagSets\TagSetPlan;
use App\Web\Services\FilterRuleText;

/**
 * What an import of a tag set adds, as the Tag Sets view and its review draw it: the plan, with each
 * rule's conditions and file match in the filter builder's words.
 *
 * @phpstan-import-type PlanArray from TagSetPlan
 */
final class TagSetPlanWords
{
    private function __construct() {}

    /** @return array<string, mixed> */
    public static function of(TagSetPlan $plan, LibraryVocabulary $vocabulary): array
    {
        $said = $plan->toArray();
        foreach ($said['rules'] as $position => $rule) {
            $said['rules'][$position] += ['when' => self::when($rule['conditions'], $vocabulary), 'mode' => self::mode($rule['file_match_mode'], $rule['assignment_mode'], $rule['file_extensions'])];
        }

        return $said + ['taken' => $plan->takenCount()];
    }

    /**
     * The conditions that are on, joined by their And and Or.
     *
     * @param list<array<string, mixed>> $conditions
     */
    private static function when(array $conditions, LibraryVocabulary $vocabulary): string
    {
        $text = '';
        $connector = '';
        foreach ($conditions as $condition) {
            if (($condition['enabled'] ?? true) === false) {
                continue;
            }
            $described = FilterRuleText::describe($condition, $vocabulary);
            $text .= ($text === '' ? '' : ' ' . $connector . ' ') . $described;
            $connector = ($condition['connector'] ?? 'and') === 'or' ? 'or' : 'and';
        }

        return $text;
    }

    /**
     * How the rule decides a title from its files, the files it looks at among them, and whether
     * it takes its tags off again.
     */
    private static function mode(string $fileMatch, string $assignment, string $extensions): string
    {
        $files = $extensions === '' ? 'file' : $extensions . ' file';

        return match ($fileMatch) {
            'every_file' => 'When every ' . $files . ' of the title matches',
            'no_file' => 'When no ' . $files . ' of the title matches',
            default => 'When a ' . $files . ' of the title matches',
        } . ($assignment === 'maintain' ? ', and takes its tags off when the title stops matching.' : ', and leaves its tags on.');
    }
}
