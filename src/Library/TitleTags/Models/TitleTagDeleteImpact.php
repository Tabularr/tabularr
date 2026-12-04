<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

use App\Core\Utils\ListWords;

/**
 * What deleting one tag removes, and what stops it.
 *
 * A blocker is a saved filter, style, rule condition or safety policy that matches on the
 * tag. Deleting the tag would widen or switch off each of them without a trace, so a blocker
 * refuses the delete until the user edits it or merges the tag.
 */
final readonly class TitleTagDeleteImpact
{
    /** The name each blocker kind has in a sentence. */
    private const array KIND_NAMES = [
        'filter' => 'the saved filter',
        'style' => 'the style',
        'rule' => 'the rule',
        'policy' => 'the safety policy',
    ];

    /**
     * @param list<array{kind: 'filter'|'style'|'rule'|'policy', name: string}> $blockers
     * @param list<string> $rulesDeleted rules that add only this tag, deleted with it
     * @param list<string> $rulesKept rules that keep adding their other tags
     */
    public function __construct(
        public int $titleCount,
        public array $blockers,
        public array $rulesDeleted,
        public array $rulesKept,
        public int $workspaceCount,
    ) {}

    public function isBlocked(): bool
    {
        return $this->blockers !== [];
    }

    /** Each blocker as a phrase, such as "the saved filter Kids 4K". */
    public static function blockerPhrase(string $kind, string $name): string
    {
        return (self::KIND_NAMES[$kind] ?? 'the preset') . ' ' . $name;
    }

    /** The refusal a blocked delete answers with. */
    public function refusal(string $label): string
    {
        $phrases = array_map(
            static fn(array $blocker): string => self::blockerPhrase($blocker['kind'], $blocker['name']),
            $this->blockers,
        );

        return sprintf(
            '%s is used by %s. Edit %s or merge the tag into another.',
            $label,
            ListWords::joined($phrases),
            count($this->blockers) === 1 ? 'it' : 'them',
        );
    }
}
