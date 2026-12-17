<?php

declare(strict_types=1);

namespace App\Web\Presenters\Diff;

/**
 * What a feature hands the diff for one row: which Before cues became which After cues, and
 * what it says about them.
 *
 * `$before` and `$after` are offsets into the two cue lists, so a merge holds several Before
 * offsets, a split several After offsets, a removed cue no After offset and an added cue no
 * Before offset. A group with no kinds is unchanged. `$label` replaces the kinds' labels on
 * the note line, as Clean's Kept does. `$afterMarks` puts a word under an After cue's time,
 * by its offset, as Cover's Bridged does. `$markWords` marks the words a row of one cue on
 * each side removed and added. `$markup` draws the row's cues as the file writes them, tags
 * set apart, in a diff that otherwise draws the text a viewer sees. `$labelTooltip` is the
 * tooltip of the row's change labels, which Fix fills with a sentence for each rule that changed
 * the row's cues. `$edit` names the cue a person may edit by hand on the row's After side, and
 * `$teach` the list of the person's strings the row's cue may go to.
 */
final readonly class CueDiffGroup
{
    /**
     * @param list<int> $before
     * @param list<int> $after
     * @param list<string> $kinds
     * @param list<CueDiffNote> $notes
     * @param array<int, string> $afterMarks
     */
    public function __construct(
        public array $before,
        public array $after,
        public array $kinds = [],
        public string $label = '',
        public string $reason = '',
        public array $notes = [],
        public ?CueDiffChoice $choice = null,
        public array $afterMarks = [],
        public bool $markWords = false,
        public bool $markup = false,
        public string $labelTooltip = '',
        public ?CueDiffEdit $edit = null,
        public ?CueDiffTeach $teach = null,
    ) {}
}
