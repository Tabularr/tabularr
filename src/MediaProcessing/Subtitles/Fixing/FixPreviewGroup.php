<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * Source cues and the output cues they became, which the Fix preview shows as one row.
 *
 * `$before` and `$after` are offsets into the preview's Before and After cue lists. A merge
 * holds several Before offsets, a split several After offsets, and a removed cue no After
 * offset. An unchanged group carries no reason and no kind. `$rules` are the text rules whose
 * change lasted, each under one of the group's reasons, which {@see sentences()} says.
 */
final readonly class FixPreviewGroup
{
    /**
     * @param list<int> $before
     * @param list<int> $after
     * @param list<FixReason> $reasons
     * @param list<FixChangeKind> $kinds
     * @param list<FixRule> $rules
     */
    public function __construct(
        public array $before,
        public array $after,
        public array $reasons,
        public array $kinds,
        public bool $changed,
        public array $rules = [],
    ) {}

    /**
     * One sentence for each rule that changed the group's cues: each text rule under one of its
     * reasons, and each other reason, or a reason whose rules went unrecorded, by its own sentence.
     *
     * @return list<string>
     */
    public function sentences(): array
    {
        $sentences = [];
        foreach ($this->reasons as $reason) {
            $said = false;
            foreach ($this->rules as $rule) {
                if ($rule->reason() === $reason) {
                    $sentences[] = $rule->sentence();
                    $said = true;
                }
            }
            if (!$said) {
                $sentences[] = $reason->sentence();
            }
        }

        return array_values(array_unique($sentences));
    }
}
