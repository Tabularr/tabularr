<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Models\Result;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\Models\TitleTagRuleMatchResult;

/** Port for evaluating browser-filter conditions at durable title scope. */
interface TitleTagRuleMatcher
{
    /**
     * An empty scope means the full title catalog.
     *
     * @param list<int> $scopeTitleIds
     * @return Result<TitleTagRuleMatchResult>
     */
    public function match(TitleTagRule $rule, array $scopeTitleIds = []): Result;
}
