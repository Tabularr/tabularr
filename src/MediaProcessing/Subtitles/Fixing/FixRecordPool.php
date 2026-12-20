<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * One copy of what the cues of a run record alike.
 *
 * Most cues of a subtitle change for the same few reasons under the same few rules, and an array of
 * its own for each cue takes a third of the memory a long subtitle's run needs. A cue hands its
 * reasons or its rules in after each change and keeps the copy it gets back. One pool serves one run.
 */
final class FixRecordPool
{
    /** @var array<string, array<string, int>> */
    private array $aspects = [];

    /** @var array<string, array<string, true>> */
    private array $rules = [];

    /** @var array<string, list<FixStep>> */
    private array $steps = [];

    /** @var array<string, list<FixRule>> */
    private array $ruleLists = [];

    /**
     * @param array<string, int> $aspects Each reason's value with the aspects it changed.
     * @return array<string, int>
     */
    public function aspects(array $aspects): array
    {
        return $this->aspects[serialize($aspects)] ??= $aspects;
    }

    /**
     * @param array<string, true> $rules
     * @return array<string, true>
     */
    public function rules(array $rules): array
    {
        return $this->rules[implode(' ', array_keys($rules))] ??= $rules;
    }

    /**
     * @param array<string, int> $aspects
     * @return list<FixStep>
     */
    public function steps(array $aspects): array
    {
        return $this->steps[serialize($aspects)] ??= array_map(
            static fn(string $reason, int $changed): FixStep => new FixStep(FixReason::from($reason), $changed),
            array_keys($aspects),
            array_values($aspects),
        );
    }

    /**
     * @param array<string, true> $rules
     * @return list<FixRule>
     */
    public function ruleList(array $rules): array
    {
        return $this->ruleLists[implode(' ', array_keys($rules))] ??= array_map(FixRule::from(...), array_keys($rules));
    }
}
