<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * One tag the media manager's own rules added to or removed from a title during an Edit Title
 * Save, with the stored auto tagging rules that name it.
 *
 * `ruleNames` is empty when no stored rule names the tag, because the rules here are refreshed
 * once a day.
 */
final readonly class MediaManagerTitleTagChange
{
    /** @param list<string> $ruleNames */
    public function __construct(
        public MediaManagerTitleFieldOption $tag,
        public bool                         $added,
        public array                        $ruleNames,
    ) {}

    /** @return array{id: string, label: string, change: string, rules: list<string>} */
    public function toArray(): array
    {
        return [
            'id'     => $this->tag->value,
            'label'  => $this->tag->label,
            'change' => $this->added ? 'added' : 'removed',
            'rules'  => $this->ruleNames,
        ];
    }
}
