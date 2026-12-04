<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Search;

use App\Web\Models\MediaQueryState;

/**
 * A v1 search ready to run: the resolved rules the media table compiles, the fingerprint its
 * cursors carry, so a page is never read with another search's cursor, and a sentence for each
 * part of its preset that matches nothing.
 */
final readonly class SearchMatch
{
    /**
     * @param array<int, array<string, mixed>> $rules
     * @param list<string> $warnings
     */
    public function __construct(
        public array $rules,
        public string $fingerprint,
        public array $warnings = [],
    ) {}

    /** The media table's state for these rules, over every live file. */
    public function state(): MediaQueryState
    {
        return MediaQueryState::forFilterRules($this->rules);
    }
}
