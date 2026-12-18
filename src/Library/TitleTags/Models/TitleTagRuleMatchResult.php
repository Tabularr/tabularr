<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

/** Three-valued title-boundary match result produced by the shared filter compiler. */
final readonly class TitleTagRuleMatchResult
{
    /**
     * @param list<int> $matchingTitleIds
     * @param list<int> $nonMatchingTitleIds
     * @param list<int> $unknownTitleIds
     * @param list<string> $unknownReasons
     * @param string $conditionsText the conditions in the filter builder's words, or '' when the matcher has none
     * @param list<int> $waitingTitleIds the unknown titles that wait for a value Tabularr is working out again
     */
    public function __construct(
        public array $matchingTitleIds,
        public array $nonMatchingTitleIds,
        public array $unknownTitleIds,
        public array $unknownReasons,
        public string $conditionsText = '',
        public array $waitingTitleIds = [],
    ) {}
}
