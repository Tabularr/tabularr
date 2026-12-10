<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

use App\Core\Utils\CountFormatter;

/** What an import of a tag set added: its rules, all off, its new tags and groups, and the tags it merged. */
final readonly class TagSetImported
{
    /** @param list<int> $ruleIds the rules added, each off */
    public function __construct(
        public array $ruleIds,
        public int $addedTags,
        public int $mergedTags,
        public int $addedGroups,
    ) {}

    /** The answer a person reads after the import. */
    public function sentence(): string
    {
        $parts = array_filter([
            $this->addedTags > 0 ? CountFormatter::withNoun($this->addedTags, 'tag', 'tags') : '',
            $this->addedGroups > 0 ? CountFormatter::withNoun($this->addedGroups, 'group', 'groups') : '',
            $this->ruleIds !== [] ? CountFormatter::withNoun(count($this->ruleIds), 'rule', 'rules') . ', each off' : '',
        ]);
        $added = $parts === [] ? 'Nothing new was added' : 'Added ' . self::joined(array_values($parts));
        $merged = $this->mergedTags > 0 ? ', and ' . CountFormatter::withNoun($this->mergedTags, 'tag joins the tag', 'tags join the tags') . ' of the same name here' : '';
        $next = $this->ruleIds === [] ? '' : ' Preview in a rule’s menu shows the titles it would tag, and turning the rule on tags them.';

        return $added . $merged . '.' . $next;
    }

    /** @param list<string> $parts */
    private static function joined(array $parts): string
    {
        return count($parts) < 3 ? implode(' and ', $parts) : implode(', ', array_slice($parts, 0, -1)) . ', and ' . $parts[count($parts) - 1];
    }
}
