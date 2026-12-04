<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

/**
 * One auto tagging rule as its app reports it.
 *
 * A rule adds `$tagIds` to every item it matches. With `$removeAutomatically` it also takes
 * them off every item it stops matching. This app reads rules and never edits one.
 */
final readonly class RemoteAutoTagRule
{
    /** @param list<int> $tagIds the remote tag ids the rule adds, ascending */
    public function __construct(
        public int $remoteRuleId,
        public string $name,
        public bool $removeAutomatically,
        public array $tagIds,
    ) {}
}
